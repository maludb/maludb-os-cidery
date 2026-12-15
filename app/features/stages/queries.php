<?php
declare(strict_types=1);

// Production stages (app.stages; db/031 made them setup data). A built-in stage keeps its code and cannot be deleted;
// a client's own stage can be deleted while nothing names it. Inactive stages are not offered to recipes and specs.
const STAGE_CODE_PATTERN = '/^[a-z][a-z0-9_]{1,29}$/';
const STAGE_SORTS = ['display_order' => 's.display_order', 'code' => 's.code', 'name' => 's.name'];
const STAGE_COLUMNS = 's.id, s.code, s.name, s.beverage_types, s.display_order, s.is_terminal, s.is_builtin, s.active,
    (SELECT count(*) FROM app.recipe_stages rs WHERE rs.stage_code = s.code) AS recipe_count,
    (SELECT count(*) FROM app.batches b WHERE b.current_stage_code = s.code) AS batch_count';
/** The stage a packaging run puts a batch in: it stays active. */
const STAGE_ALWAYS_ACTIVE = ['package'];

function find_stages(PDO $pdo, string $search = '', string $sort = 'display_order', int $page = 1): array
{
    $where = '';
    $params = [];
    if ($search !== '') {
        $where = ' WHERE (s.code ILIKE :s OR s.name ILIKE :s)';
        $params['s'] = '%' . $search . '%';
    }
    return paged_query($pdo,
        'SELECT ' . STAGE_COLUMNS . ' FROM app.stages s' . $where . ' ORDER BY ' . order_by($sort, STAGE_SORTS, 'display_order') . ', s.name',
        'SELECT count(*) FROM app.stages s' . $where, $params, $page);
}

function find_stage(PDO $pdo, int $id): ?array
{
    $statement = $pdo->prepare('SELECT ' . STAGE_COLUMNS . ' FROM app.stages s WHERE s.id = :id');
    $statement->execute(['id' => $id]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

/** A client's own stage: used by every beverage type, never terminal. */
function insert_stage(PDO $pdo, string $code, string $name, int $displayOrder, bool $active): array
{
    $statement = $pdo->prepare("INSERT INTO app.stages (code, name, beverage_types, display_order, is_terminal, is_builtin, active)
        VALUES (:code, :name, '{cider,wine,beer}', :display_order, false, false, :active)
        RETURNING id, code, name, display_order, is_terminal, is_builtin, active");
    $statement->execute(['code' => $code, 'name' => $name, 'display_order' => $displayOrder, 'active' => $active ? 't' : 'f']);
    return $statement->fetch();
}

/** The name, order and active state; the code never changes (eight tables refer to it). */
function update_stage(PDO $pdo, int $id, string $name, int $displayOrder, bool $active): array
{
    $statement = $pdo->prepare('UPDATE app.stages SET name = :name, display_order = :display_order, active = :active WHERE id = :id
        RETURNING id, code, name, display_order, is_terminal, is_builtin, active');
    $statement->execute(['id' => $id, 'name' => $name, 'display_order' => $displayOrder, 'active' => $active ? 't' : 'f']);
    $row = $statement->fetch();
    if ($row === false) {
        throw new RuntimeException('Stage not found.');
    }
    return $row;
}

/** Deletes a client's own stage; recipes, batches, readings and the rest refer to it, so one in use fails with a foreign-key error. */
function delete_stage(PDO $pdo, int $id): bool
{
    $statement = $pdo->prepare('DELETE FROM app.stages WHERE id = :id AND NOT is_builtin');
    $statement->execute(['id' => $id]);
    return $statement->rowCount() > 0;
}

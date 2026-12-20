<?php
declare(strict_types=1);

function find_client_settings(PDO $pdo): array
{
    $row = $pdo->query("SELECT id, client_name, subdomain, timezone, volume_display_unit, mass_display_unit, fruit_display_unit, address, phone, email,
        EXISTS (SELECT 1 FROM app.client_logo) AS has_logo, (settings #>> '{equipment,double_booking}') = 'allow' AS equipment_double_booking FROM app.client_settings WHERE id = 1")->fetch();
    if ($row === false) {
        throw new RuntimeException('Client settings row is missing.');
    }
    return $row;
}

/** Units as code => "code (name)" for one dimension; $nonBaseOnly drops the metric base unit. */
function settings_unit_options(PDO $pdo, string $dimension, bool $nonBaseOnly = false): array
{
    $statement = $pdo->prepare('SELECT code, name FROM app.units WHERE dimension = :d' . ($nonBaseOnly ? ' AND NOT is_base' : '') . ' ORDER BY display_order');
    $statement->execute(['d' => $dimension]);
    $options = [];
    foreach ($statement->fetchAll() as $row) {
        $options[$row['code']] = $row['code'] . ' (' . $row['name'] . ')';
    }
    return $options;
}

/** The company's details for the documents it sends (db/044): address, phone, email; each may be null. */
function update_company_details(PDO $pdo, ?string $address, ?string $phone, ?string $email): void
{
    $pdo->prepare('UPDATE app.client_settings SET address = :a, phone = :p, email = :e WHERE id = 1')->execute(['a' => $address, 'p' => $phone, 'e' => $email]);
}

/** The company's logo: [mime_type, bytes], or null when none is stored. */
function find_client_logo(PDO $pdo): ?array
{
    $row = $pdo->query("SELECT mime_type, encode(data, 'base64') AS data FROM app.client_logo WHERE id = 1")->fetch();
    return $row === false ? null : [$row['mime_type'], (string) base64_decode((string) $row['data'])];
}

function save_client_logo(PDO $pdo, string $mimeType, string $bytes): void
{
    $statement = $pdo->prepare("INSERT INTO app.client_logo (id, mime_type, data) VALUES (1, :m, decode(:d, 'base64'))
        ON CONFLICT (id) DO UPDATE SET mime_type = EXCLUDED.mime_type, data = EXCLUDED.data, updated_at = now()");
    $statement->execute(['m' => $mimeType, 'd' => base64_encode($bytes)]);
}

function delete_client_logo(PDO $pdo): void
{
    $pdo->exec('DELETE FROM app.client_logo');
}

function update_client_settings(PDO $pdo, string $clientName, string $timezone, string $volumeDisplayUnit, string $massDisplayUnit, string $fruitDisplayUnit): array
{
    $statement = $pdo->prepare(<<<'SQL'
        UPDATE app.client_settings
        SET client_name = :client_name, timezone = :timezone, volume_display_unit = :volume, mass_display_unit = :mass, fruit_display_unit = :fruit
        WHERE id = 1
        RETURNING id, client_name, subdomain, timezone, volume_display_unit, mass_display_unit, fruit_display_unit
    SQL);
    $statement->execute(['client_name' => $clientName, 'timezone' => $timezone, 'volume' => $volumeDisplayUnit, 'mass' => $massDisplayUnit, 'fruit' => $fruitDisplayUnit]);
    return $statement->fetch();
}

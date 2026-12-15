<?php /** @var array $stats  @var array $recent  @var array $orders  @var array $planning  @var array $user  (a card shows to a holder of its right) */ ?>
<?= view('shared/page-header.php', ['title' => 'Dashboard', 'screen' => 'dashboard', 'crumbs' => ['Dashboard' => null]]) ?>
<div class="main-content" id="dashboard-content">
    <div class="row">
        <?php
        $cards = [
            ['id' => 'vessels-in-use', 'right' => 'processing.read', 'icon' => 'feather-droplet', 'label' => 'Vessels in use', 'value' => $stats['vessels_in_use'], 'total' => $stats['vessels_total'], 'sub' => 'of all vessels', 'color' => 'primary'],
            ['id' => 'batches-active', 'right' => 'processing.read', 'icon' => 'feather-activity', 'label' => 'Active batches', 'value' => $stats['batches_active'], 'total' => null, 'sub' => 'in fermentation or maturation', 'color' => 'info'],
            ['id' => 'lots-quarantine', 'right' => 'receiving.read', 'icon' => 'feather-alert-circle', 'label' => 'Lots in quarantine', 'value' => $stats['lots_quarantine'], 'total' => null, 'sub' => 'awaiting release', 'color' => 'warning'],
            ['id' => 'orders-open', 'right' => 'purchasing.read', 'icon' => 'feather-truck', 'label' => 'Open purchase orders', 'value' => $stats['po_open'], 'total' => null, 'sub' => $stats['po_overdue'] . ' overdue' . (($stats['po_draft'] ?? 0) > 0 ? ' · ' . $stats['po_draft'] . ' draft' : ''), 'color' => 'success'],
            ['id' => 'customer-orders-due', 'right' => 'sales.read', 'icon' => 'feather-shopping-cart', 'label' => 'Orders due this week', 'value' => $orders['due_this_week'], 'total' => null, 'sub' => $orders['overdue'] . ' overdue', 'color' => 'info', 'url' => '/orders/'],
            ['id' => 'customer-orders-at-risk', 'right' => 'packaging.read', 'icon' => 'feather-alert-triangle', 'label' => 'Orders at risk', 'value' => $orders['at_risk'], 'total' => null, 'sub' => 'due in 14 days, still to package', 'color' => 'danger', 'url' => '/orders/to-package'],
            ['id' => 'batches-to-start', 'right' => 'processing.read', 'icon' => 'feather-calendar', 'label' => 'Batches to start', 'value' => $planning['batches'], 'total' => null, 'sub' => 'pitch by next week' . ($planning['batches_late'] ? ', ' . $planning['batches_late'] . ' late' : ''), 'color' => 'primary', 'url' => '/planning/production'],
            ['id' => 'items-to-order', 'right' => 'purchasing.read', 'icon' => 'feather-shopping-bag', 'label' => 'Items to order', 'value' => $planning['items'], 'total' => null, 'sub' => 'order by next week' . ($planning['items_late'] ? ', ' . $planning['items_late'] . ' late' : '') . ($planning['items_no_lead'] ? ', ' . $planning['items_no_lead'] . ' without lead time' : ''), 'color' => 'warning', 'url' => '/planning/purchasing'],
        ];
        $cards = array_values(array_filter($cards, static fn(array $card): bool => user_has_right($user, $card['right'])));
        foreach ($cards as $card):
            $pct = $card['total'] ? (int) round(100 * $card['value'] / max(1, $card['total'])) : null;
        ?>
        <div class="col-xxl-3 col-md-6" id="dashboard-stat-<?= e($card['id']) ?>">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex align-items-start justify-content-between mb-4">
                        <div class="d-flex gap-4 align-items-center">
                            <div class="avatar-text avatar-lg bg-gray-200"><i class="<?= e($card['icon']) ?>"></i></div>
                            <div>
                                <div class="fs-4 fw-bold text-dark"><span class="counter"><?= e($card['value']) ?></span></div>
                                <h3 class="fs-13 fw-semibold text-truncate-1-line"><?php if (isset($card['url'])): ?><a <?= nav_attrs($card['url']) ?> id="dashboard-stat-<?= e($card['id']) ?>-link"><?= e($card['label']) ?></a><?php else: ?><?= e($card['label']) ?><?php endif; ?></h3>
                            </div>
                        </div>
                    </div>
                    <div class="pt-4">
                        <div class="d-flex align-items-center justify-content-between">
                            <span class="fs-12 fw-medium text-muted text-truncate-1-line"><?= e($card['sub']) ?></span>
                            <?php if ($pct !== null): ?><div class="w-100 text-end"><span class="fs-12 text-dark"><?= e($card['value']) ?> / <?= e($card['total']) ?></span> <span class="fs-11 text-muted">(<?= e($pct) ?>%)</span></div><?php endif; ?>
                        </div>
                        <?php if ($pct !== null): ?><div class="progress mt-2 ht-3"><div class="progress-bar bg-<?= e($card['color']) ?>" role="progressbar" style="width: <?= e($pct) ?>%"></div></div><?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
        <?php if ($cards === [] && $recent === null): ?>
        <div class="col-lg-12" id="dashboard-empty"><div class="card"><div class="card-body text-muted">Use the menu to open the screens your roles give you.</div></div></div>
        <?php endif; ?>
        <?php if ($recent !== null): ?>
        <div class="col-lg-12" id="dashboard-recent">
            <div class="card">
                <div class="card-header">
                    <h5 class="card-title">Recent activity</h5>
                    <div class="card-header-action">
                        <div class="dropdown">
                            <a href="javascript:void(0);" class="avatar-text avatar-sm" data-bs-toggle="dropdown" data-bs-offset="25, 25"><div data-bs-toggle="tooltip" title="Options"><i class="feather-more-vertical"></i></div></a>
                            <div class="dropdown-menu dropdown-menu-end" id="dashboard-recent-menu">
                                <a href="/activity/" class="dropdown-item" hx-get="/activity/" hx-target="#page-content" hx-swap="innerHTML" hx-push-url="/activity/"><i class="feather-list"></i>View all</a>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="card-body custom-card-action p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0" id="dashboard-recent-table">
                            <thead class="thead-light"><tr>
                                <th id="dashboard-recent-col-when">When</th>
                                <th id="dashboard-recent-col-who">Who</th>
                                <th id="dashboard-recent-col-action">Action</th>
                                <th id="dashboard-recent-col-record">Record</th>
                            </tr></thead>
                            <tbody id="dashboard-recent-tbody">
                                <?php if ($recent === []): ?>
                                    <tr id="dashboard-recent-empty"><td colspan="4" class="text-center text-muted py-4">No activity yet.</td></tr>
                                <?php endif; ?>
                                <?php foreach ($recent as $row): ?>
                                    <tr id="activity-row-<?= e($row['id']) ?>">
                                        <td id="activity-row-<?= e($row['id']) ?>-when"><?= e(format_datetime($row['occurred_at'])) ?></td>
                                        <td id="activity-row-<?= e($row['id']) ?>-who"><?= e($row['actor_name'] ?? $row['actor_label']) ?></td>
                                        <td id="activity-row-<?= e($row['id']) ?>-action"><span class="badge bg-soft-info text-info"><?= e(str_replace('_', ' ', $row['action'])) ?></span> <small class="text-muted"><?= e($row['screen'] ?? '') ?></small></td>
                                        <td id="activity-row-<?= e($row['id']) ?>-record"><?= e(trim(($row['entity_type'] ?? '') . ' ' . ($row['entity_label'] ?? ''))) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

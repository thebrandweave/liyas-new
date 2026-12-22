<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../includes/activity_logger.php';
require_once __DIR__ . '/../includes/functions.php';

date_default_timezone_set('Asia/Kolkata');

$current_page = "orders";
$page_title   = "Warehouse Orders";

// Filters from request
$status_filter = strtolower(trim($_GET['filter'] ?? 'all'));
$zone_filter   = trim($_GET['zone'] ?? 'all');
$shop_filter   = trim($_GET['shop'] ?? 'all');
$search        = trim($_GET['search'] ?? '');
$page          = max(1, (int)($_GET['page'] ?? 1));
$per_page      = 25;
$offset        = ($page - 1) * $per_page;

// Handle status update
$success_message = '';
$error_message   = '';
if (isset($_GET['added'])) { $success_message = "Order created successfully!"; }
if (isset($_GET['updated'])) { $success_message = "Order updated successfully!"; }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_status'])) {
    $order_id   = (int)($_POST['order_id'] ?? 0);
    $new_status = $_POST['status'] ?? '';
    $allowed    = ['pending', 'processing', 'shipped', 'delivered', 'cancelled', 'returned'];
    $is_ajax    = (isset($_POST['ajax']) && $_POST['ajax'] === '1') || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');

    if ($order_id > 0 && in_array($new_status, $allowed)) {
        try {
            $oldStmt = $pdo->prepare("SELECT status FROM orders WHERE order_id = ?");
            $oldStmt->execute([$order_id]);
            $old_status = (string)$oldStmt->fetchColumn();

            $upStmt = $pdo->prepare("UPDATE orders SET status = ?, updated_at = NOW() WHERE order_id = ?");
            $upStmt->execute([$new_status, $order_id]);

            // Adjust stock if cancelled / un-cancelled
            handleOrderStatusStockChange($pdo, $order_id, $old_status, $new_status);
            $ordZoneId = (int)($pdo->query("SELECT zone_id FROM orders WHERE order_id = {$order_id}")->fetchColumn() ?: 0);
            handleOrderCancellationRestockAndAmount($pdo, $order_id, $ordZoneId, $old_status, $new_status);

            // Update reward progress if delivered, cancelled, or un-delivered
            if ($new_status === 'delivered' || $old_status === 'delivered' || $new_status === 'cancelled') {
                $oData = $pdo->prepare("SELECT shop_name, customer_name, phone FROM orders WHERE order_id = ?");
                $oData->execute([$order_id]);
                $ord = $oData->fetch(PDO::FETCH_ASSOC);
                if ($ord) {
                    $sName = !empty($ord['shop_name']) ? $ord['shop_name'] : (!empty($ord['customer_name']) ? $ord['customer_name'] : '');
                    if ($sName !== '') {
                        updateShopRewardProgress($pdo, $sName, $ord['phone'] ?? '');
                    }
                }
            }

            quickLog($pdo, 'update_status', 'order', $order_id, "Updated order #{$order_id} status to {$new_status}");
            $success_message = "Order status updated to " . ucfirst($new_status);

            if ($is_ajax) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => true, 'message' => $success_message]);
                exit;
            }
        } catch (PDOException $e) {
            $error_message = "Error updating status: " . $e->getMessage();
            if ($is_ajax) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'message' => $error_message]);
                exit;
            }
        }
    } else {
        if ($is_ajax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'Invalid order ID or status']);
            exit;
        }
    }
}

// Handle Vehicle Assignment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['assign_vehicle'])) {
    $order_id   = (int)($_POST['order_id'] ?? 0);
    $vehicle_id = (int)($_POST['vehicle_id'] ?? 0);
    $is_ajax    = (isset($_POST['ajax']) && $_POST['ajax'] === '1') || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');

    if ($order_id > 0) {
        if ($vehicle_id > 0) {
            $res = assignOrderToVehicle($pdo, $order_id, $vehicle_id);
            if ($res['success']) {
                $vehNumStmt = $pdo->prepare("SELECT vehicle_number FROM vehicles WHERE id = ?");
                $vehNumStmt->execute([$vehicle_id]);
                $vNum = $vehNumStmt->fetchColumn() ?: ('#' . $vehicle_id);
                quickLog($pdo, 'assign_vehicle', 'order', $order_id, "Assigned order #{$order_id} to vehicle {$vNum}");
                $success_message = "Order successfully assigned to vehicle {$vNum}!";
            } else {
                $error_message = $res['error'] ?? "Failed to assign vehicle.";
            }
        } else {
            $res = unassignOrderFromVehicle($pdo, $order_id);
            if ($res['success']) {
                quickLog($pdo, 'unassign_vehicle', 'order', $order_id, "Removed order #{$order_id} from vehicle");
                $success_message = "Vehicle unassigned from order.";
            } else {
                $error_message = $res['error'] ?? "Failed to unassign vehicle.";
            }
        }

        if ($is_ajax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success'    => empty($error_message),
                'message'    => empty($error_message) ? $success_message : $error_message,
                'vehicle_id' => $vehicle_id
            ]);
            exit;
        }
    } else {
        if ($is_ajax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'Invalid order ID']);
            exit;
        }
    }
}

// Load zones for filter dropdown
$zones_list = $pdo->query("SELECT id, name, slug FROM zones ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

// Load Vehicless for assignment
$all_vehicles = $pdo->query("
    SELECT v.id, v.vehicle_number, v.vehicle_name, v.zone_id, z.name as zone_name
    FROM vehicles v 
    LEFT JOIN zones z ON v.zone_id = z.id 
    WHERE v.status != 'deleted' 
    ORDER BY v.vehicle_number ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Load all active shops for dropdown
$shops_list = getAllShopsList($pdo);

// Build query
$where_params = [];
$where_clauses = [];

if ($status_filter === 'unchecked') {
    $where_clauses[] = "o.zone_id IS NOT NULL AND o.zone_id > 0 AND o.is_zone_read = 0 AND o.status != 'cancelled'";
} elseif ($status_filter !== 'all' && in_array($status_filter, ['pending', 'processing', 'shipped', 'delivered', 'cancelled', 'returned'])) {
    $where_clauses[] = "LOWER(o.status) = :status";
    $where_params[':status'] = $status_filter;
}

if ($zone_filter !== 'all' && !empty($zone_filter)) {
    if (is_numeric($zone_filter)) {
        $where_clauses[] = "o.zone_id = :zone_id";
        $where_params[':zone_id'] = (int)$zone_filter;
    } else {
        $where_clauses[] = "z.slug = :zone_slug";
        $where_params[':zone_slug'] = $zone_filter;
    }
}

if (!empty($shop_filter) && $shop_filter !== 'all') {
    $where_clauses[] = "TRIM(COALESCE(NULLIF(TRIM(o.shop_name), ''), TRIM(o.customer_name), '')) = :shop_filter";
    $where_params[':shop_filter'] = $shop_filter;
}

if (!empty($search)) {
    $cleanSearch = trim($search);
    $cleanSearchNum = ltrim($cleanSearch, '#');
    $orderIdSearch = (is_numeric($cleanSearchNum) && (int)$cleanSearchNum > 0) ? (int)$cleanSearchNum : -1;

    $where_clauses[] = "(
        CONCAT_WS(' ', o.shop_name, o.customer_name, o.phone, o.location, o.order_number, r.bill_number) LIKE :search
        OR o.order_id = :order_id_search
    )";
    $where_params[':search'] = "%$cleanSearch%";
    $where_params[':order_id_search'] = $orderIdSearch;
}

// Calculate Shop Delivery Stats Summary if a shop is filtered or searched
$shopSummary = null;
if (!empty($shop_filter) && $shop_filter !== 'all') {
    $shopSummary = getShopDeliveredCasesSummary($pdo, $shop_filter);
} elseif (!empty($search)) {
    foreach ($shops_list as $sh) {
        if (strcasecmp($sh['shop_name'], $search) === 0) {
            $shopSummary = getShopDeliveredCasesSummary($pdo, $sh['shop_name']);
            break;
        }
    }
}

$where_sql = !empty($where_clauses) ? "WHERE " . implode(" AND ", $where_clauses) : "";

// Count total matching
$count_query = "
    SELECT COUNT(*) 
    FROM orders o 
    LEFT JOIN zones z ON o.zone_id = z.id
    LEFT JOIN receipts r ON o.order_id = r.order_id
    $where_sql
";
$cntStmt = $pdo->prepare($count_query);
foreach ($where_params as $k => $v) {
    if ($k === ':order_id_search' || $k === ':zone_id') {
        $cntStmt->bindValue($k, $v, PDO::PARAM_INT);
    } else {
        $cntStmt->bindValue($k, $v, PDO::PARAM_STR);
    }
}
$cntStmt->execute();
$total_orders_count = (int)$cntStmt->fetchColumn();
$total_pages = ceil($total_orders_count / $per_page);

// Fetch orders with zone and product details
$orders_query = "
    SELECT 
        o.*,
        z.name as zone_name,
        z.slug as zone_slug,
        p.product_name,
        p.name as fallback_product_name,
        p.net_content,
        p.net_content_unit,
        u.name as web_user_name,
        r.bill_number,
        r.cash_amount as receipt_cash,
        r.credited_amount as receipt_credit,
        r.due_amount as receipt_due,
        r.payment_type as receipt_payment_type,
        0.00 AS prior_due_amount,
        COALESCE(o.vehicle_id, (SELECT vl.vehicle_id FROM vehicle_loads vl WHERE vl.order_id = o.order_id AND vl.is_active = 1 LIMIT 1)) AS resolved_vehicle_id,
        veh.vehicle_number AS assigned_vehicle_number,
        veh.vehicle_name AS assigned_vehicle_name,
        (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.order_id) AS items_count,
        (SELECT GROUP_CONCAT(CONCAT(COALESCE(p2.product_name, p2.name), ' (', oi2.quantity, 'cs', IF(oi2.is_extra = 1 OR oi2.price_at_purchase = 0, ' - Extra', ''), ')') SEPARATOR ', ') 
         FROM order_items oi2 
         JOIN products p2 ON oi2.product_id = p2.product_id 
         WHERE oi2.order_id = o.order_id) AS items_summary
    FROM orders o
    LEFT JOIN zones z ON o.zone_id = z.id
    LEFT JOIN products p ON o.product_id = p.product_id
    LEFT JOIN users u ON o.user_id = u.user_id
    LEFT JOIN receipts r ON o.order_id = r.order_id
    LEFT JOIN vehicles veh ON veh.id = o.vehicle_id
    $where_sql
    ORDER BY o.created_at DESC
    LIMIT :limit OFFSET :offset
";
$stmt = $pdo->prepare($orders_query);
foreach ($where_params as $k => $v) {
    if ($k === ':order_id_search' || $k === ':zone_id') {
        $stmt->bindValue($k, $v, PDO::PARAM_INT);
    } else {
        $stmt->bindValue($k, $v, PDO::PARAM_STR);
    }
}
$stmt->bindValue(':limit', (int)$per_page, PDO::PARAM_INT);
$stmt->bindValue(':offset', (int)$offset, PDO::PARAM_INT);
$stmt->execute();
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
attachPriorDues($pdo, $orders);

// Global status breakdown counts
$counts_data = $pdo->query("
    SELECT 
        COUNT(*) as total,
        SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
        SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END) as processing,
        SUM(CASE WHEN status = 'shipped' THEN 1 ELSE 0 END) as shipped,
        SUM(CASE WHEN status = 'delivered' THEN 1 ELSE 0 END) as delivered,
        SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled
    FROM orders
")->fetch(PDO::FETCH_ASSOC);

// Count active orders not yet checked by delivery zones
$unchecked_count = (int)$pdo->query("
    SELECT COUNT(*) 
    FROM orders 
    WHERE zone_id IS NOT NULL AND zone_id > 0 AND is_zone_read = 0 AND status != 'cancelled'
")->fetchColumn();

// Helper to render table body rows consistently for initial page load and AJAX refreshes
function renderOrdersTbodyRows(array $orders, string $status_filter = 'all', string $zone_filter = 'all'): string {
    ob_start();
    if (empty($orders)) {
        ?>
        <tr class="orders-empty-row">
            <td colspan="9" class="orders-empty-cell" style="text-align: center; padding: 3rem; color: #64748b;">
                No orders matching your criteria. <a href="create.php" style="color: var(--blue);">Create an order</a>
            </td>
        </tr>
        <?php
    } else {
        foreach ($orders as $order) {
            $displayOrderNum = $order['order_number'] ?: ('#' . $order['order_id']);
            $shopName = htmlspecialchars($order['shop_name'] ?: ($order['customer_name'] ?: ($order['web_user_name'] ?: 'Customer #' . $order['user_id'])));
            $prodName = htmlspecialchars($order['product_name'] ?: ($order['fallback_product_name'] ?: 'Due Clearance'));
            $zoneDisplay = htmlspecialchars($order['zone_name'] ?: 'Unassigned');
            $zoneSlug = htmlspecialchars($order['zone_slug'] ?? '');
            ?>
            <tr data-order-id="<?= (int)$order['order_id'] ?>">
                <td class="col-id" data-label="Order ID">
                    <div class="td-val">
                        <div class="td-inline-flex" style="display: flex; align-items: center; gap: 4px; flex-wrap: wrap;">
                            <a href="view.php?id=<?= (int)$order['order_id'] ?>" style="font-weight: 600; color: #2563eb; text-decoration: none;">
                                <?= htmlspecialchars($displayOrderNum) ?>
                            </a>
                            <?php if ((int)($order['is_reorder'] ?? 0) === 1): ?>
                                <span style="background: #eff6ff; color: #2563eb; border: 1px solid #bfdbfe; font-size: 10px; font-weight: 700; padding: 1px 5px; border-radius: 4px; display: inline-flex; align-items: center; gap: 2px;" title="<?= !empty($order['parent_order_id']) ? 'Reordered from Order #' . $order['parent_order_id'] : 'Reorder' ?>">
                                    🔁 Reorder <?= !empty($order['parent_order_id']) ? '(#' . $order['parent_order_id'] . ')' : '' ?>
                                </span>
                            <?php endif; ?>
                            <?php if (!empty($order['zone_name'])): ?>
                                <?php if ((int)$order['is_zone_read'] === 1): ?>
                                    <i class='bx bx-check-double' id="zone-check-icon-<?= (int)$order['order_id'] ?>" style="color: #059669; font-size: 22px;" title="<?= !empty($order['zone_read_at']) ? 'Checked by ' . $zoneDisplay . ' on ' . date('d M, h:i A', strtotime($order['zone_read_at'])) : 'Checked by ' . $zoneDisplay ?>"></i>
                                <?php else: ?>
                                    <span class="order-num-status-dot unread" id="zone-check-icon-<?= (int)$order['order_id'] ?>" title="Waiting for <?= $zoneDisplay ?> to check"></span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($order['bill_number'])): ?>
                            <div style="font-size: 11px; color: #c61b1b; font-weight: 500;">
                                <span>Bill No</span> <?= htmlspecialchars($order['bill_number']) ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </td>
                <td class="col-shop" data-label="Shop / Customer">
                    <div class="td-val">
                        <div class="td-inline-flex" style="font-weight: 600; color: #1e293b; display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                            <span><?= $shopName ?></span>
                            <?php if ((float)($order['prior_due_amount'] ?? 0) > 0): ?>
                                <span style="background: #fef2f2; color: #dc2626; border: 1px solid #fecaca; font-size: 10px; font-weight: 700; padding: 1px 6px; border-radius: 4px; display: inline-flex; align-items: center; gap: 3px;" title="Shop has prior pending due from earlier deliveries">
                                    <i class='bx bxs-error-circle'></i> Prior Due: <?= formatCurrency($order['prior_due_amount']) ?>
                                </span>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($order['location'])): ?>
                            <div style="font-size: 12px; color: #64748b;">
                                <i class='bx bx-map-pin' style="font-size: 11px;"></i>
                                <?= nl2br(htmlspecialchars(wordwrap($order['location'], 30, "\n", true))) ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($order['phone'])): ?>
                            <div style="font-size: 12px; color: #64748b;">
                                <i class='bx bx-phone' style="font-size: 11px;"></i> <?= htmlspecialchars($order['phone']) ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </td>
                <td class="col-zone" data-label="Zone">
                    <div class="td-val">
                        <?php if (!empty($order['zone_name'])): ?>
                            <span class="order-zone-tag">
                                <?= $zoneDisplay ?>
                            </span>
                            <div style="margin-top: 4px;">
                                <?php if ((int)$order['is_zone_read'] !== 1): ?>
                                    <span class="zone-seen-badge unread" id="zone-status-badge-<?= (int)$order['order_id'] ?>" title="Waiting for <?= $zoneDisplay ?> to open / check">
                                        <i class='bx bx-bell'></i> Unchecked
                                    </span>
                                <?php endif; ?>
                            </div>
                        <?php else: ?>
                            <span class="order-zone-tag none">Central</span>
                        <?php endif; ?>

                        <?php if (!empty($order['assigned_vehicle_number'])): ?>
                            <div style="margin-top: 5px;">
                                <span class="order-veh-badge" style="display: inline-flex; align-items: center; gap: 4px; padding: 2px 7px; border-radius: 5px; font-size: 11px; font-weight: 600; background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe;" title="Assigned Delivery Vehicle: <?= htmlspecialchars($order['assigned_vehicle_number']) ?><?= !empty($order['assigned_vehicle_name']) ? ' (' . htmlspecialchars($order['assigned_vehicle_name']) . ')' : '' ?>">
                                    <i class='bx bxs-truck' style="color: #2563eb;"></i> <?= htmlspecialchars($order['assigned_vehicle_number']) ?>
                                </span>
                            </div>
                        <?php else: ?>
                            <div style="margin-top: 5px;">
                                <span style="display: inline-flex; align-items: center; gap: 3px; font-size: 11px; color: #94a3b8; font-weight: 500;" title="No delivery vehicle assigned">
                                    <i class='bx bx-car' style="font-size: 12px;"></i> No Vehicle
                                </span>
                            </div>
                        <?php endif; ?>
                    </div>
                </td>
                <td class="col-product" data-label="Product">
                    <div class="td-val">
                        <div class="td-inline-flex" style="font-weight: 600; color: #1e293b; display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                            <span><?= $prodName ?></span>
                            <?php if ((int)($order['items_count'] ?? 0) > 1): ?>
                                <span style="background: #eff6ff; color: #2563eb; border: 1px solid #bfdbfe; font-size: 11px; padding: 1px 6px; border-radius: 4px; font-weight: 700;" title="<?= htmlspecialchars($order['items_summary'] ?? '') ?>">
                                    +<?= ((int)$order['items_count'] - 1) ?> more
                                </span>
                            <?php endif; ?>
                        </div>
                        <?php if ((int)($order['items_count'] ?? 0) > 1 && !empty($order['items_summary'])): ?>
                            <div style="font-size: 11px; color: #64748b; margin-top: 2px;" title="<?= htmlspecialchars($order['items_summary']) ?>">
                                <?= htmlspecialchars($order['items_summary']) ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </td>
                <td class="col-qty" data-label="Qty">
                    <div class="td-val">
                        <strong style="font-size: 14px;"><?= (int)$order['quantity'] ?></strong> <span style="font-size: 11px; color: #64748b;">Cases total</span>
                    </div>
                </td>
                <td class="col-amount" data-label="Amount">
                    <div class="td-val">
                        <div style="font-weight: 600; color: #0f172a; font-size: 14px;">
                            <?= formatCurrency($order['total_amount']) ?>
                        </div>
                        <?php if ((float)$order['discount'] > 0): ?>
                            <div style="font-size: 11px; color: #ef4444;">
                                - <?= formatCurrency($order['discount']) ?> off
                            </div>
                        <?php endif; ?>
                        <?php 
                        $adminCash = (float)($order['receipt_cash'] ?? 0);
                        $adminDue = (float)($order['receipt_due'] ?? 0);
                        $adminCredit = (float)($order['receipt_credit'] ?? 0);
                        ?>
                        <?php if (!empty($order['bill_number'])): ?>
                            <div class="td-amount-breakdown" style="margin-top: 4px; display: flex; flex-direction: column; gap: 2px;">
                                <?php if ($adminCash > 0): ?>
                                    <span style="font-size: 11px; color: #059669; font-weight: 600;">Cash: <?= formatCurrency($adminCash) ?></span>
                                <?php endif; ?>
                                <?php if ($adminCredit > 0): ?>
                                    <span style="font-size: 11px; color: #2563eb; font-weight: 600;">UPI: <?= formatCurrency($adminCredit) ?></span>
                                <?php endif; ?>
                                <?php if ($adminDue > 0): ?>
                                    <span style="font-size: 11px; color: #dc2626; font-weight: 700; background: #fee2e2; padding: 1px 5px; border-radius: 3px; display: inline-block; width: fit-content;" title="Credit / Outstanding Due on this bill">Credit: <?= formatCurrency($adminDue) ?></span>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </td>
                <td class="col-status" data-label="Status">
                    <div class="td-val">
                        <?php
                            $st = strtolower(trim((string)$order['status']));
                            $statusClasses = [
                                'pending'    => 'status-pending',
                                'processing' => 'status-processing',
                                'shipped'    => 'status-shipped',
                                'delivered'  => 'status-delivered',
                                'cancelled'  => 'status-cancelled',
                                'returned'   => 'status-returned'
                            ];
                            $currentStatusClass = $statusClasses[$st] ?? 'status-pending';
                        ?>
                        <form action="index.php?filter=<?= urlencode($status_filter) ?>&zone=<?= urlencode($zone_filter) ?>" method="POST" style="margin: 0;" class="status-update-form" data-order-id="<?= (int)$order['order_id'] ?>">
                            <input type="hidden" name="update_status" value="1">
                            <input type="hidden" name="order_id" value="<?= (int)$order['order_id'] ?>">
                            <select name="status" class="status-select-input <?= $currentStatusClass ?>" onchange="handleOrderStatusChange(this, <?= (int)$order['order_id'] ?>)">
                                <option value="pending" <?= ($st === 'pending') ? 'selected' : '' ?>>Pending</option>
                                <option value="processing" <?= ($st === 'processing') ? 'selected' : '' ?>>Processing</option>
                                <option value="shipped" <?= ($st === 'shipped') ? 'selected' : '' ?>>Shipped</option>
                                <option value="delivered" <?= ($st === 'delivered') ? 'selected' : '' ?>>Delivered</option>
                                <option value="cancelled" <?= ($st === 'cancelled') ? 'selected' : '' ?>>Cancelled</option>
                                <option value="returned" <?= ($st === 'returned') ? 'selected' : '' ?>>Returned</option>
                            </select>
                        </form>
                    </div>
                </td>
                <td class="col-date" data-label="Date">
                    <div class="td-val">
                        <div style="font-size: 13px; color: #475569;">
                            <?= date('d M Y', strtotime($order['created_at'])) ?>
                        </div>
                        <div style="font-size: 11px; color: #94a3b8;">
                            <?= date('h:i A', strtotime($order['created_at'])) ?>
                        </div>
                    </div>
                </td>
                <td class="col-actions" data-label="Actions" style="position: relative;">
                    <div class="td-val">
                        <div class="action-menu">
                            <button type="button"
                                    class="three-dot-btn"
                                    onclick="toggleActionMenu(this)"
                                    title="More actions"
                                    aria-label="More actions"
                                    aria-expanded="false">
                                <i class='bx bx-dots-vertical-rounded'></i>
                            </button>

                            <div class="action-dropdown">
                                <a href="view.php?id=<?= (int)$order['order_id'] ?>">
                                    <i class='bx bx-show'></i> View
                                </a>

                                <a href="create.php?reorder_id=<?= (int)$order['order_id'] ?>">
                                    <i class='bx bx-refresh'></i> Reorder
                                </a>

                                <a href="edit.php?id=<?= (int)$order['order_id'] ?>">
                                    <i class='bx bx-edit'></i> Edit
                                </a>

                                <button type="button" class="three-dot-menu-item" onclick="openAdminAssignVehicleModal(<?= (int)$order['order_id'] ?>, '<?= htmlspecialchars(addslashes($displayOrderNum), ENT_QUOTES, 'UTF-8') ?>', <?= (int)($order['resolved_vehicle_id'] ?? 0) ?>, <?= (int)($order['zone_id'] ?? 0) ?>)" style="width: 100%; text-align: left; background: none; border: none; padding: 8px 10px; font-size: 13px; color: #334155; display: flex; align-items: center; gap: 9px; cursor: pointer; border-radius: 5px; white-space: nowrap;">
                                    <i class='bx bxs-truck' style="color: #2563eb; font-size: 17px;"></i> <?= !empty($order['assigned_vehicle_number']) ? 'Change Vehicle' : 'Assign Vehicle' ?>
                                </button>

                                <a href="delete.php?id=<?= (int)$order['order_id'] ?>"
                                   class="delete-action"
                                   onclick="return confirm('Are you sure you want to delete order <?= htmlspecialchars(addslashes($displayOrderNum), ENT_QUOTES, 'UTF-8') ?>?');">
                                    <i class='bx bx-trash'></i> Delete
                                </a>
                            </div>
                        </div>
                    </div>
                </td>
            </tr>
            <?php
        }
    }
    return ob_get_clean();
}

// Helper to render pagination HTML
function renderOrdersPagination(int $page, int $total_pages, string $status_filter = 'all', string $zone_filter = 'all', string $search = '', string $shop_filter = 'all'): string {
    if ($total_pages <= 1) {
        return '';
    }
    $extraShop = (!empty($shop_filter) && $shop_filter !== 'all') ? ('&shop=' . urlencode($shop_filter)) : '';
    ob_start();
    ?>
    <div class="orders-pagination">
        <?php for ($i = 1; $i <= $total_pages; $i++): ?>
            <a href="index.php?page=<?= $i ?>&filter=<?= urlencode($status_filter) ?>&zone=<?= urlencode($zone_filter) ?>&search=<?= urlencode($search) ?><?= $extraShop ?>" 
               class="orders-page-link <?= ($i === $page) ? 'active' : '' ?>">
                <?= $i ?>
            </a>
        <?php endfor; ?>
    </div>
    <?php
    return ob_get_clean();
}

// Handle AJAX Polling Request
if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success'            => true,
        'total_orders_count' => (int)$total_orders_count,
        'total_formatted'    => number_format($total_orders_count),
        'counts'             => [
            'total'      => (int)($counts_data['total'] ?? 0),
            'unchecked'  => (int)$unchecked_count,
            'pending'    => (int)($counts_data['pending'] ?? 0),
            'processing' => (int)($counts_data['processing'] ?? 0),
            'shipped'    => (int)($counts_data['shipped'] ?? 0),
            'delivered'  => (int)($counts_data['delivered'] ?? 0),
            'cancelled'  => (int)($counts_data['cancelled'] ?? 0),
        ],
        'tbody_html'         => renderOrdersTbodyRows($orders, $status_filter, $zone_filter),
        'pagination_html'    => renderOrdersPagination($page, $total_pages, $status_filter, $zone_filter, $search, $shop_filter),
        'max_order_id'       => !empty($orders) ? (int)$orders[0]['order_id'] : 0,
    ]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Orders Management - Liyas Admin</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="../assets/css/prody-admin.css?v=<?= filemtime(__DIR__ . '/../assets/css/prody-admin.css') ?>">
    <style>
        body { font-family: 'Poppins', sans-serif; }
        /* Prevent flex child overflow on desktop */
        .main-content {
            min-width: 0;
        }
        table th, thead th, th {
            color: #000000 !important;
            font-weight: 700 !important;
        }
        .filter-bar {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 1.25rem;
        }
        .status-pill-group {
            display: inline-flex;
            background: #fff;
            border: 1px solid var(--border-light);
            border-radius: 8px;
            padding: 3px;
            overflow-x: auto;
            max-width: 100%;
            -webkit-overflow-scrolling: touch;
        }
        .orders-filter-form {
            display: flex;
            gap: 8px;
            align-items: center;
            flex-wrap: wrap;
        }
        .orders-search-group {
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .orders-search-input {
            width: 190px;
            height: 38px;
            padding: 0.45rem 0.75rem;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            font-size: 13px;
            font-family: inherit;
            background: #fff;
            color: #1e293b;
            outline: none;
            transition: border-color 0.15s, box-shadow 0.15s;
        }
        .orders-search-input:focus,
        .zone-select-filter:focus {
            border-color: #2563eb;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
        }
        .orders-search-btn {
            height: 38px;
            padding: 0 12px;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            background: #fff;
            color: #334155;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            font-size: 16px;
            transition: all 0.15s;
        }
        .orders-search-btn:hover {
            background: #f1f5f9;
            color: #0f172a;
        }
        .orders-reset-btn {
            height: 38px;
            padding: 0 12px;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            background: #f1f5f9;
            color: #475569;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            white-space: nowrap;
        }
        .orders-reset-btn:hover {
            background: #e2e8f0;
            color: #0f172a;
        }

        .table-card {
            background: var(--bg-white);
            border: 1px solid var(--border-light);
            border-radius: 8px;
            overflow: hidden;
        }

        .table-responsive-wrapper {
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }

        /* Clean Desktop Table Sizing */
        .orders-table {
            width: 100%;
            border-collapse: collapse;
        }
        .orders-table th {
            padding: 11px 12px !important;
            font-size: 11.5px;
            white-space: nowrap;
        }
        .orders-table td {
            padding: 11px 12px !important;
            font-size: 13px;
            vertical-align: top;
        }
        .orders-table td.col-shop,
        .orders-table td.col-product {
            white-space: normal;
            min-width: 150px;
            max-width: 240px;
            word-break: break-word;
        }
        .orders-table td.col-zone {
            white-space: normal;
            min-width: 120px;
        }
        .orders-table td.col-actions {
            text-align: center;
            width: 56px;
        }

        /* Clean Add Order Button */
        .btn-add-order {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            padding: 9px 16px;
            border-radius: 8px;
            background: #2563eb;
            color: #ffffff;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            white-space: nowrap;
            box-shadow: 0 1px 3px rgba(37, 99, 235, 0.25);
            transition: background 0.15s, transform 0.15s;
        }
        .btn-add-order:hover {
            background: #1d4ed8;
            color: #ffffff;
            transform: translateY(-1px);
        }

        /* Pagination */
        .orders-pagination {
            padding: 1.15rem;
            display: flex;
            justify-content: center;
            align-items: center;
            flex-wrap: wrap;
            gap: 6px;
            border-top: 1px solid var(--border-light);
        }
        .orders-page-link {
            padding: 6px 12px;
            border-radius: 6px;
            text-decoration: none;
            font-size: 13px;
            font-weight: 500;
            background: #f1f5f9;
            color: #334155;
            transition: all 0.15s;
        }
        .orders-page-link:hover {
            background: #e2e8f0;
        }
        .orders-page-link.active {
            background: #2563eb;
            color: #ffffff;
        }

        .action-menu {
            position: relative;
            display: inline-block;
        }

        .three-dot-btn {
            width: 34px;
            height: 34px;
            display: flex;
            align-items: center;
            justify-content: center;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            background: #ffffff;
            color: #334155;
            cursor: pointer;
            font-size: 22px;
            transition: background 0.2s;
        }

        .three-dot-btn:hover {
            background: #f1f5f9;
        }

        .action-dropdown {
            display: none;
            position: fixed;
            min-width: 160px;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.15);
            padding: 6px;
            z-index: 99999;
        }

        .action-dropdown.dropup {
            box-shadow: 0 -10px 25px rgba(0, 0, 0, 0.15);
        }

        .action-dropdown.show {
            display: block;
        }

        .action-dropdown a {
            display: flex;
            align-items: center;
            gap: 9px;
            padding: 9px 10px;
            color: #334155;
            text-decoration: none;
            font-size: 13px;
            border-radius: 5px;
            white-space: nowrap;
        }

        .action-dropdown a i {
            font-size: 17px;
        }

        .action-dropdown a:hover,
        .action-dropdown .three-dot-menu-item:hover {
            background: #f1f5f9 !important;
        }

        .action-dropdown a.delete-action {
            color: #dc2626;
        }

        .action-dropdown a.delete-action:hover {
            background: #fef2f2 !important;
        }
        .status-pill {
            padding: 6px 14px;
            font-size: 13px;
            font-weight: 500;
            color: #64748b;
            text-decoration: none;
            border-radius: 6px;
            white-space: nowrap;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: 0.15s;
        }
        .status-pill:hover {
            color: #1e293b;
            background: #f8fafc;
        }
        .status-pill.active {
            background: #2563eb;
            color: #fff;
            font-weight: 600;
        }
        .badge-count-pill {
            background: rgba(0,0,0,0.1);
            padding: 1px 6px;
            border-radius: 10px;
            font-size: 11px;
            transition: all 0.2s;
        }
        .status-pill.active .badge-count-pill {
            background: rgba(255,255,255,0.25);
            color: #fff;
        }
        .zone-select-filter {
            height: 38px;
            padding: 0.45rem 0.75rem;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            font-size: 13px;
            font-family: inherit;
            background: #fff;
            color: #1e293b;
            outline: none;
        }
        /* Inline Status Dropdown Select */
        .status-select-input {
            padding: 5px 24px 5px 11px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 700;
            border: 1.5px solid transparent;
            cursor: pointer;
            outline: none;
            transition: all 0.2s ease;
            -webkit-appearance: none;
            -moz-appearance: none;
            appearance: none;
            background-repeat: no-repeat;
            background-position: right 8px center;
            background-size: 11px;
            display: inline-block;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05);
            line-height: 1.3;
        }

        .status-select-input:hover {
            filter: brightness(0.96);
            transform: translateY(-0.5px);
        }

        .status-select-input:focus {
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.18);
        }

        .status-select-input.status-pending {
            background-color: #fef3c7 !important;
            color: #92400e !important;
            border-color: #fcd34d !important;
            background-image: url("data:image/svg+xml;charset=UTF-8,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='%2392400e'%3E%3Cpath d='M7 10l5 5 5-5z'/%3E%3C/svg%3E");
        }

        .status-select-input.status-processing {
            background-color: #dbeafe !important;
            color: #1d4ed8 !important;
            border-color: #93c5fd !important;
            background-image: url("data:image/svg+xml;charset=UTF-8,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='%231d4ed8'%3E%3Cpath d='M7 10l5 5 5-5z'/%3E%3C/svg%3E");
        }

        .status-select-input.status-shipped {
            background-color: #f3e8ff !important;
            color: #7e22ce !important;
            border-color: #d8b4fe !important;
            background-image: url("data:image/svg+xml;charset=UTF-8,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='%237e22ce'%3E%3Cpath d='M7 10l5 5 5-5z'/%3E%3C/svg%3E");
        }

        .status-select-input.status-delivered {
            background-color: #dcfce7 !important;
            color: #15803d !important;
            border-color: #86efac !important;
            background-image: url("data:image/svg+xml;charset=UTF-8,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='%2315803d'%3E%3Cpath d='M7 10l5 5 5-5z'/%3E%3C/svg%3E");
        }

        .status-select-input.status-cancelled {
            background-color: #fee2e2 !important;
            color: #b91c1c !important;
            border-color: #fca5a5 !important;
            background-image: url("data:image/svg+xml;charset=UTF-8,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='%23b91c1c'%3E%3Cpath d='M7 10l5 5 5-5z'/%3E%3C/svg%3E");
        }

        .status-select-input.status-returned {
            background-color: #ede9fe !important;
            color: #6d28d9 !important;
            border-color: #c4b5fd !important;
            background-image: url("data:image/svg+xml;charset=UTF-8,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='%236d28d9'%3E%3Cpath d='M7 10l5 5 5-5z'/%3E%3C/svg%3E");
        }

        .status-select-input option {
            background: #ffffff;
            color: #1e293b;
            font-weight: 500;
        }
        .order-zone-tag {
            background: #f0fdf4;
            color: #166534;
            border: 1px solid #bbf7d0;
            padding: 2px 8px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: 500;
            display: inline-block;
        }
        .order-zone-tag.none {
            background: #f1f5f9;
            color: #64748b;
            border-color: #e2e8f0;
        }

        .zone-seen-badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 11px;
            font-weight: 600;
            padding: 2px 7px;
            border-radius: 6px;
            white-space: nowrap;
            transition: all 0.3s ease;
        }
        .zone-seen-badge.seen {
            background: #ecfdf5;
            color: #059669;
            border: 1px solid #a7f3d0;
        }
        .zone-seen-badge.unread {
            background: #fffbeb;
            color: #d97706;
            border: 1px solid #fde68a;
        }
        .order-num-status-dot {
            display: inline-block;
            width: 7px;
            height: 7px;
            border-radius: 50%;
            margin-left: 4px;
            vertical-align: middle;
        }
        .order-num-status-dot.unread {
            background: #f59e0b;
            box-shadow: 0 0 0 2px rgba(245, 158, 11, 0.25);
            animation: pulse-dot 1.5s infinite;
        }
        @keyframes pulse-dot {
            0%, 100% { transform: scale(1); }
            50% { transform: scale(1.3); }
        }
        @keyframes status-highlight {
            0% { background: #bbf7d0; transform: scale(1.1); }
            100% { background: #ecfdf5; transform: scale(1); }
        }

        /* Live 3s Refresh Indicator */
        .live-indicator {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 11px;
            font-weight: 600;
            color: #059669;
            background: #ecfdf5;
            border: 1px solid #a7f3d0;
            padding: 3px 9px;
            border-radius: 14px;
            transition: all 0.25s ease;
        }
        .live-indicator.fetching {
            background: #eff6ff;
            color: #2563eb;
            border-color: #bfdbfe;
        }
        .live-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #10b981;
            display: inline-block;
            transition: background-color 0.25s;
        }
        .live-indicator.fetching .live-dot {
            background: #3b82f6;
            animation: live-pulse 0.5s infinite alternate;
        }
        @keyframes live-pulse {
            0% { transform: scale(0.8); opacity: 0.7; }
            100% { transform: scale(1.3); opacity: 1; }
        }

        /* Responsive Breakpoints (Tablet & Mobile) */
        @media (max-width: 1180px) {
            .filter-bar {
                flex-direction: column;
                align-items: stretch;
            }
            .status-pill-group {
                width: 100%;
            }
            .orders-filter-form {
                width: 100%;
            }
            .orders-search-group {
                flex: 1 1 220px;
            }
            .orders-search-input {
                width: 100%;
                flex: 1;
            }
        }

        @media (max-width: 768px) {
            .orders-filter-form {
                display: grid !important;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 8px !important;
            }
            .orders-filter-form .zone-select-filter {
                width: 100% !important;
                max-width: 100% !important;
                flex: none !important;
            }
            .orders-search-group {
                grid-column: 1 / -1;
                width: 100%;
                display: flex;
                flex-wrap: nowrap;
                gap: 6px;
            }
            .orders-search-group .orders-search-input {
                flex: 1 1 auto !important;
                width: auto !important;
                min-width: 0 !important;
            }
            .orders-search-btn {
                flex: 0 0 42px !important;
                width: 42px !important;
            }
            .orders-reset-btn {
                grid-column: 1 / -1;
                justify-content: center;
                width: 100%;
            }
            .btn-add-order {
                width: 100%;
            }

            /* Mobile Order Cards (replaces wide 9-column table on small screens) */
            .table-card {
                background: transparent;
                border: none;
            }
            .table-card .table-header {
                background: #ffffff;
                border: 1px solid var(--border-light);
                border-radius: 10px;
                margin-bottom: 10px;
                padding: 12px 14px !important;
            }
            .table-responsive-wrapper {
                overflow-x: visible;
            }
            .orders-table,
            .orders-table thead,
            .orders-table tbody,
            .orders-table tr,
            .orders-table td {
                display: block;
                width: 100%;
                min-width: 0 !important;
            }
            .orders-table thead {
                display: none;
            }
            .orders-table tbody tr {
                background: #ffffff;
                border: 1px solid #e2e8f0;
                border-radius: 12px;
                margin-bottom: 12px;
                box-shadow: 0 1px 3px rgba(15, 23, 42, 0.05);
                overflow: hidden;
            }
            .orders-table tbody tr:hover {
                background: #ffffff;
            }
            .orders-table td {
                display: flex;
                justify-content: space-between;
                align-items: flex-start;
                gap: 12px;
                padding: 10px 14px !important;
                border: none !important;
                border-bottom: 1px solid #f1f5f9 !important;
                white-space: normal !important;
                min-width: 0 !important;
                max-width: none !important;
                width: 100% !important;
                text-align: right;
            }
            .orders-table td:last-child {
                border-bottom: none !important;
                align-items: center;
            }
            .orders-table td::before {
                content: attr(data-label);
                font-size: 11px;
                font-weight: 700;
                text-transform: uppercase;
                letter-spacing: 0.04em;
                color: #64748b;
                flex-shrink: 0;
                padding-top: 2px;
                text-align: left;
            }
            .orders-table td .td-val {
                min-width: 0;
                flex: 1;
                text-align: right;
            }
            .orders-table td .td-inline-flex {
                justify-content: flex-end;
            }
            .orders-table td .td-amount-breakdown {
                align-items: flex-end;
            }
            .orders-table td.col-id {
                background: #f8fafc;
            }
            .orders-table td.orders-empty-cell {
                display: block !important;
                text-align: center !important;
                padding: 2.5rem 1rem !important;
            }
            .orders-table td.orders-empty-cell::before {
                content: none !important;
            }
            .orders-pagination {
                background: #ffffff;
                border: 1px solid var(--border-light);
                border-radius: 10px;
                margin-top: 4px;
            }
            .shop-delivery-banner {
                padding: 14px 16px !important;
            }
            .shop-banner-stats > div {
                flex: 1 1 calc(50% - 8px);
                min-width: 110px !important;
            }
        }

        @media (max-width: 480px) {
            .orders-filter-form {
                grid-template-columns: 1fr;
            }
            .shop-banner-stats > div {
                flex: 1 1 100%;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <?php include __DIR__ . '/../includes/sidebar.php'; ?>
        
        <div class="main-content">
            <div class="header">
                <div class="breadcrumb"><i class='bx bx-cart'></i> <span>Orders</span></div>
           
            </div>
            
            <div class="content-area">
                <?php if (!empty($success_message)): ?><div class="alert alert-success" style="padding: 12px 16px; background: #d1fae5; color: #065f46; border-radius: 8px; margin-bottom: 1.5rem;"><?= htmlspecialchars($success_message) ?></div><?php endif; ?>
                <?php if (!empty($error_message)): ?><div class="alert alert-error" style="padding: 12px 16px; background: #fee2e2; color: #991b1b; border-radius: 8px; margin-bottom: 1.5rem;"><?= htmlspecialchars($error_message) ?></div><?php endif; ?>

                <!-- Filters Bar -->
                <div class="filter-bar">
                    <!-- Status Filter Pills -->
                    <div class="status-pill-group">
                        <a href="index.php?filter=all&zone=<?= urlencode($zone_filter) ?>&shop=<?= urlencode($shop_filter) ?>&search=<?= urlencode($search) ?>" class="status-pill <?= ($status_filter === 'all') ? 'active' : '' ?>">
                            All Orders <span class="badge-count-pill" id="badge-count-all"><?= (int)($counts_data['total'] ?? 0) ?></span>
                        </a>
                        <a href="index.php?filter=unchecked&zone=<?= urlencode($zone_filter) ?>&shop=<?= urlencode($shop_filter) ?>&search=<?= urlencode($search) ?>" id="pill-unchecked" class="status-pill <?= ($status_filter === 'unchecked') ? 'active' : '' ?>" style="<?= ($unchecked_count > 0 && $status_filter !== 'unchecked') ? 'border: 1px solid #fde68a; background: #fffbeb; color: #b45309;' : '' ?>" title="Orders assigned to zones that have not yet been checked by delivery staff">
                            <i class='bx bx-bell' style="font-size: 14px;"></i> Unchecked <span class="badge-count-pill" id="badge-count-unchecked" style="<?= ($unchecked_count > 0 && $status_filter !== 'unchecked') ? 'background: #d97706; color: #fff;' : '' ?>"><?= $unchecked_count ?></span>
                        </a>
                        <a href="index.php?filter=pending&zone=<?= urlencode($zone_filter) ?>&shop=<?= urlencode($shop_filter) ?>&search=<?= urlencode($search) ?>" class="status-pill <?= ($status_filter === 'pending') ? 'active' : '' ?>">
                            Pending <span class="badge-count-pill" id="badge-count-pending"><?= (int)($counts_data['pending'] ?? 0) ?></span>
                        </a>
                        <a href="index.php?filter=processing&zone=<?= urlencode($zone_filter) ?>&shop=<?= urlencode($shop_filter) ?>&search=<?= urlencode($search) ?>" class="status-pill <?= ($status_filter === 'processing') ? 'active' : '' ?>">
                            Processing <span class="badge-count-pill" id="badge-count-processing"><?= (int)($counts_data['processing'] ?? 0) ?></span>
                        </a>
                        <a href="index.php?filter=shipped&zone=<?= urlencode($zone_filter) ?>&shop=<?= urlencode($shop_filter) ?>&search=<?= urlencode($search) ?>" class="status-pill <?= ($status_filter === 'shipped') ? 'active' : '' ?>">
                            Shipped <span class="badge-count-pill" id="badge-count-shipped"><?= (int)($counts_data['shipped'] ?? 0) ?></span>
                        </a>
                        <a href="index.php?filter=delivered&zone=<?= urlencode($zone_filter) ?>&shop=<?= urlencode($shop_filter) ?>&search=<?= urlencode($search) ?>" class="status-pill <?= ($status_filter === 'delivered') ? 'active' : '' ?>">
                            Delivered <span class="badge-count-pill" id="badge-count-delivered"><?= (int)($counts_data['delivered'] ?? 0) ?></span>
                        </a>
                        <a href="index.php?filter=cancelled&zone=<?= urlencode($zone_filter) ?>&shop=<?= urlencode($shop_filter) ?>&search=<?= urlencode($search) ?>" class="status-pill <?= ($status_filter === 'cancelled') ? 'active' : '' ?>">
                            Cancelled <span class="badge-count-pill" id="badge-count-cancelled"><?= (int)($counts_data['cancelled'] ?? 0) ?></span>
                        </a>
                    </div>

                    <!-- Zone, Shop Filter & Search -->
                    <form action="index.php" method="GET" class="orders-filter-form">
                        <input type="hidden" name="filter" value="<?= htmlspecialchars($status_filter) ?>">
                        
                        <select name="zone" class="zone-select-filter" onchange="this.form.submit()">
                            <option value="all" <?= ($zone_filter === 'all' || empty($zone_filter)) ? 'selected' : '' ?>>All Zones</option>
                            <?php foreach ($zones_list as $z): ?>
                                <option value="<?= htmlspecialchars($z['slug']) ?>" <?= ($zone_filter === $z['slug'] || (is_numeric($zone_filter) && (int)$zone_filter === (int)$z['id'])) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($z['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>

                        <select name="shop" class="zone-select-filter" onchange="this.form.submit()" style="max-width: 190px;">
                            <option value="all" <?= ($shop_filter === 'all' || empty($shop_filter)) ? 'selected' : '' ?>>All Shops</option>
                            <?php foreach ($shops_list as $sh): ?>
                                <option value="<?= htmlspecialchars($sh['shop_name']) ?>" <?= (strcasecmp($shop_filter, $sh['shop_name']) === 0) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($sh['shop_name']) ?> (<?= (int)$sh['order_count'] ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>

                        <div class="orders-search-group">
                            <input type="search" name="search" placeholder="Search orders..." value="<?= htmlspecialchars($search) ?>" class="orders-search-input">
                            <button type="submit" class="orders-search-btn" title="Search"><i class='bx bx-search'></i></button>
                        </div>
                        <?php if ($shop_filter !== 'all' || $zone_filter !== 'all' || !empty($search) || $status_filter !== 'all'): ?>
                            <a href="index.php" class="orders-reset-btn" title="Reset all filters">
                                <i class='bx bx-x'></i> Reset
                            </a>
                        <?php endif; ?>
                    </form>
                </div>

                <!-- Shop Delivered Cases History Banner -->
                <?php if (!empty($shopSummary) && !empty($shopSummary['shop_name'])): ?>
                    <div class="shop-delivery-banner" style="background: linear-gradient(135deg, #1e3a8a 0%, #1e40af 100%); color: #fff; padding: 18px 22px; border-radius: 12px; margin-bottom: 1.5rem; box-shadow: 0 4px 15px rgba(30, 64, 175, 0.15); animation: fadeIn 0.3s ease;">
                        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 14px;">
                            <div>
                                <div style="display: flex; align-items: center; gap: 8px;">
                                    <span style="font-size: 22px;">🏪</span>
                                    <h3 style="font-size: 18px; font-weight: 700; margin: 0; color: #fff;"><?= htmlspecialchars($shopSummary['shop_name']) ?></h3>
                                    <span style="background: rgba(255,255,255,0.2); padding: 2px 8px; border-radius: 12px; font-size: 11px; font-weight: 600;">Delivery History</span>
                                </div>
                                <div style="font-size: 12px; color: #bfdbfe; margin-top: 4px;">
                                    Delivered Orders: <strong><?= $shopSummary['total_delivered_orders'] ?></strong> of <?= $shopSummary['total_all_orders'] ?> total orders
                                    <?php if ($shopSummary['last_order_date']): ?> &bull; Last Order: <?= date('d M Y', strtotime($shopSummary['last_order_date'])) ?><?php endif; ?>
                                    <?php if ($shopSummary['total_due'] > 0): ?> &bull; <span style="color: #fca5a5; font-weight: 700;">Outstanding Due: <?= formatCurrency($shopSummary['total_due']) ?></span><?php endif; ?>
                                </div>
                            </div>
                            <div class="shop-banner-stats" style="display: flex; gap: 10px; flex-wrap: wrap;">
                                <div style="background: rgba(255,255,255,0.12); padding: 8px 14px; border-radius: 8px; text-align: center; min-width: 110px;">
                                    <div style="font-size: 11px; text-transform: uppercase; color: #93c5fd; font-weight: 600;">Previous Orders</div>
                                    <div style="font-size: 20px; font-weight: 800;"><?= number_format($shopSummary['previous_cases']) ?> <span style="font-size: 11px; font-weight: 500;">cases</span></div>
                                    <div style="font-size: 10px; color: #bfdbfe;"><?= $shopSummary['previous_orders_count'] ?> initial order<?= $shopSummary['previous_orders_count'] === 1 ? '' : 's' ?></div>
                                </div>
                                <div style="background: rgba(255,255,255,0.12); padding: 8px 14px; border-radius: 8px; text-align: center; min-width: 110px;">
                                    <div style="font-size: 11px; text-transform: uppercase; color: #a7f3d0; font-weight: 600;">🔁 Reorders</div>
                                    <div style="font-size: 20px; font-weight: 800; color: #6ee7b7;"><?= number_format($shopSummary['reorder_cases']) ?> <span style="font-size: 11px; font-weight: 500;">cases</span></div>
                                    <div style="font-size: 10px; color: #bfdbfe;"><?= $shopSummary['reorders_count'] ?> reorder<?= $shopSummary['reorders_count'] === 1 ? '' : 's' ?></div>
                                </div>
                                <div style="background: rgba(16, 185, 129, 0.3); border: 1.5px solid rgba(16, 185, 129, 0.5); padding: 8px 16px; border-radius: 8px; text-align: center; min-width: 130px;">
                                    <div style="font-size: 11px; text-transform: uppercase; color: #a7f3d0; font-weight: 700;">Total Delivered</div>
                                    <div style="font-size: 22px; font-weight: 800; color: #fff;"><?= number_format($shopSummary['total_cases']) ?> <span style="font-size: 12px; font-weight: 600;">Cases</span></div>
                                    <div style="font-size: 10px; color: #d1fae5;">Previous + Reorders</div>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Orders Table Card -->
                <div class="table-card">
                    <div class="table-header" style="display: flex; justify-content: space-between; align-items: center; padding: 1.25rem 1.5rem; flex-wrap: wrap; gap: 10px;">
                        <div class="table-title" style="font-size: 17px; font-weight: 600; display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                            <span>Orders (<span id="orders-total-count"><?= number_format($total_orders_count) ?></span> total)</span>
                            <?php if ($zone_filter !== 'all'): ?>
                                <span style="font-size: 13px; font-weight: normal; color: #2563eb;">— Filtered by Zone</span>
                            <?php endif; ?>
                          
                        </div>
                        <div class="table-actions">
                            <a href="create.php" class="btn-add-order noselect">
                                <i class='bx bx-plus'></i>
                                <span>Add Order</span>
                            </a>
                        </div>
                    </div>
                    
                    <div class="table-responsive-wrapper">
                        <table class="orders-table">
                            <thead>
                                <tr>
                                    <th>Order ID</th>
                                    <th>Shop / Customer</th>
                                    <th>Zone</th>
                                    <th>Product</th>
                                    <th>Qty</th>
                                    <th>Amount</th>
                                    <th>Status</th>
                                    <th>Date</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody id="orders-table-body">
                                <?= renderOrdersTbodyRows($orders, $status_filter, $zone_filter) ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Pagination -->
                    <div id="orders-pagination-wrapper">
                        <?= renderOrdersPagination($page, $total_pages, $status_filter, $zone_filter, $search, $shop_filter) ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Notification Sound Element -->
    <audio id="orderNotifyAudio" preload="auto">
        <source src="<?= BASE_URL ?>/assets/videos/notify.wav" type="audio/wav">
    </audio>

    <!-- Real-time 3-Second AJAX Poller & Handlers -->
    <script>
        (function() {
            const REFRESH_INTERVAL = 3000; // 3 seconds
            let isPolling = false;
            let autoRefreshPaused = false;
            let lastKnownMaxOrderId = <?= !empty($orders) ? (int)$orders[0]['order_id'] : 0 ?>;
            let lastKnownUncheckedCount = <?= (int)$unchecked_count ?>;

            // Unlock audio on first user click anywhere
            document.addEventListener('click', function unlockAudio() {
                const audio = document.getElementById('orderNotifyAudio');
                if (audio) {
                    audio.play().then(() => {
                        audio.pause();
                        audio.currentTime = 0;
                    }).catch(() => {});
                }
                document.removeEventListener('click', unlockAudio);
            }, { once: true });

            function playSound() {
                const audio = document.getElementById('orderNotifyAudio');
                if (audio) {
                    audio.currentTime = 0;
                    audio.play().catch(e => console.debug('Audio deferred until user interacts:', e));
                }
            }

            function setLiveState(isFetching) {
                const ind = document.getElementById('live-indicator');
                if (!ind) return;
                if (isFetching) {
                    ind.classList.add('fetching');
                } else {
                    ind.classList.remove('fetching');
                }
            }

            function updateBadge(id, count) {
                const el = document.getElementById(id);
                if (el) el.textContent = count;
            }

            function updateBadgesAndCounts(data) {
                if (!data || !data.counts) return;
                const c = data.counts;
                updateBadge('badge-count-all', c.total);
                updateBadge('badge-count-unchecked', c.unchecked);
                updateBadge('badge-count-pending', c.pending);
                updateBadge('badge-count-processing', c.processing);
                updateBadge('badge-count-shipped', c.shipped);
                updateBadge('badge-count-delivered', c.delivered);
                updateBadge('badge-count-cancelled', c.cancelled);

                const totalEl = document.getElementById('orders-total-count');
                if (totalEl && data.total_formatted) totalEl.textContent = data.total_formatted;

                // Unchecked pill highlight styling
                const unchPill = document.getElementById('pill-unchecked');
                const unchBadge = document.getElementById('badge-count-unchecked');
                if (unchPill && !unchPill.classList.contains('active')) {
                    if (c.unchecked > 0) {
                        unchPill.style.border = '1px solid #fde68a';
                        unchPill.style.background = '#fffbeb';
                        unchPill.style.color = '#b45309';
                        if (unchBadge) {
                            unchBadge.style.background = '#d97706';
                            unchBadge.style.color = '#fff';
                        }
                    } else {
                        unchPill.style.border = '';
                        unchPill.style.background = '';
                        unchPill.style.color = '';
                        if (unchBadge) {
                            unchBadge.style.background = '';
                            unchBadge.style.color = '';
                        }
                    }
                }
            }

            // Helper to style status select element based on selected status
            window.updateStatusSelectStyle = function(selectEl, status) {
                if (!selectEl) return;
                const s = (status || selectEl.value || '').toLowerCase().trim();
                selectEl.classList.remove(
                    'status-pending',
                    'status-processing',
                    'status-shipped',
                    'status-delivered',
                    'status-cancelled',
                    'status-returned'
                );
                if (s) {
                    selectEl.classList.add('status-' + s);
                }
            };

            window.handleOrderStatusChange = function(selectEl, orderId) {
                const form = selectEl.closest('form');
                if (!form) return;

                const newStatus = selectEl.value;

                // 1. Immediately update visual background/colors
                updateStatusSelectStyle(selectEl, newStatus);

                // 2. Prepare FormData explicitly (never rely on disabled form elements)
                const fd = new FormData();
                fd.append('update_status', '1');
                fd.append('order_id', orderId);
                fd.append('status', newStatus);
                fd.append('ajax', '1');

                autoRefreshPaused = true;
                selectEl.disabled = true;
                selectEl.style.opacity = '0.7';

                fetch('index.php', {
                    method: 'POST',
                    body: fd,
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                })
                .then(r => r.json())
                .then(res => {
                    if (res.success) {
                        selectEl.style.opacity = '1';
                        updateStatusSelectStyle(selectEl, newStatus);
                        // Blur select so pollOrders activeElement check doesn't block the refresh
                        selectEl.blur();
                        // Trigger immediate refresh after status change
                        pollOrders();
                    } else {
                        alert(res.message || 'Error updating status');
                        pollOrders();
                    }
                })
                .catch(err => {
                    console.error('AJAX status update error, submitting form normally:', err);
                    form.submit();
                })
                .finally(() => {
                    selectEl.disabled = false;
                    selectEl.style.opacity = '1';
                    autoRefreshPaused = false;
                });
            };

            function pollOrders() {
                if (autoRefreshPaused || isPolling) return;

                // Do not overwrite table while an action dropdown is open or user is interacting
                if (document.querySelector('.action-dropdown.show')) {
                    return;
                }

                const activeEl = document.activeElement;
                if (activeEl && (activeEl.tagName === 'SELECT' || activeEl.tagName === 'INPUT' || activeEl.closest('.action-menu'))) {
                    return;
                }

                isPolling = true;
                setLiveState(true);

                const currentUrl = new URL(window.location.href);
                currentUrl.searchParams.set('ajax', '1');

                fetch(currentUrl.toString(), {
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                })
                .then(res => res.json())
                .then(data => {
                    if (!data || !data.success) return;

                    // If an action dropdown opened while the AJAX was in-flight, abort DOM replacement
                    if (document.querySelector('.action-dropdown.show')) {
                        return;
                    }

                    // Detect new incoming orders or new unchecked alerts to play notification
                    if (lastKnownMaxOrderId > 0 && data.max_order_id > lastKnownMaxOrderId) {
                        playSound();
                    } else if (data.counts && data.counts.unchecked > lastKnownUncheckedCount) {
                        playSound();
                    }

                    if (data.max_order_id) {
                        lastKnownMaxOrderId = Math.max(lastKnownMaxOrderId, data.max_order_id);
                    }
                    if (data.counts) {
                        lastKnownUncheckedCount = data.counts.unchecked;
                    }

                    // Update badge counts and pill styles
                    updateBadgesAndCounts(data);

                    // Update table body
                    const tbody = document.getElementById('orders-table-body');
                    if (tbody && data.tbody_html !== undefined) {
                        tbody.innerHTML = data.tbody_html;
                        // Ensure all rendered status selects have matching background colors
                        tbody.querySelectorAll('.status-select-input').forEach(function(sel) {
                            updateStatusSelectStyle(sel, sel.value);
                        });
                    }

                    // Update pagination
                    const pagWrap = document.getElementById('orders-pagination-wrapper');
                    if (pagWrap && data.pagination_html !== undefined) {
                        pagWrap.innerHTML = data.pagination_html;
                    }
                })
                .catch(err => {
                    console.debug('Orders auto-refresh poll error:', err);
                })
                .finally(() => {
                    isPolling = false;
                    setLiveState(false);
                });
            }

            // Initial style pass on load
            document.querySelectorAll('.status-select-input').forEach(function(sel) {
                updateStatusSelectStyle(sel, sel.value);
            });

            // Expose immediate poll trigger
            window.pollOrdersNow = pollOrders;

            // Schedule 3-second auto-refresh
            setInterval(pollOrders, REFRESH_INTERVAL);
        })();

        function closeAllActionMenus() {
            document.querySelectorAll('.action-dropdown.show').forEach(menu => {
                menu.classList.remove('show');
                menu.classList.remove('dropup');
                menu.style.top = '';
                menu.style.bottom = '';
                menu.style.right = '';
                menu.style.left = '';
                menu.style.maxHeight = '';
                if (menu.previousElementSibling) {
                    menu.previousElementSibling.setAttribute('aria-expanded', 'false');
                }
            });
        }

        function toggleActionMenu(button) {
            const currentMenu = button.nextElementSibling;
            if (!currentMenu) return;
            const isOpen = currentMenu.classList.contains('show');

            // Close all open menus first
            closeAllActionMenus();

            // Toggle the clicked menu
            if (!isOpen) {
                // Show temporarily to measure
                currentMenu.classList.add('show');
                button.setAttribute('aria-expanded', 'true');

                const btnRect = button.getBoundingClientRect();
                const menuWidth = currentMenu.offsetWidth || 160;
                const menuHeight = currentMenu.offsetHeight || 170;
                const viewportWidth = document.documentElement.clientWidth || window.innerWidth;
                const viewportHeight = document.documentElement.clientHeight || window.innerHeight;

                // Horizontal positioning: align right edge of dropdown with right edge of button
                let rightPos = viewportWidth - btnRect.right;
                if (rightPos < 10) rightPos = 10;
                if (viewportWidth - rightPos < menuWidth + 10) {
                    rightPos = Math.max(10, viewportWidth - (menuWidth + 10));
                }

                // Vertical positioning: choose dropup or dropdown cleanly
                const spaceBelow = viewportHeight - btnRect.bottom;
                const spaceAbove = btnRect.top;

                if (spaceBelow < menuHeight + 12 && spaceAbove > spaceBelow) {
                    // Dropup: above button
                    currentMenu.classList.add('dropup');
                    currentMenu.style.top = 'auto';
                    currentMenu.style.bottom = (viewportHeight - btnRect.top + 6) + 'px';
                    if (spaceAbove < menuHeight + 12) {
                        currentMenu.style.maxHeight = Math.max(120, spaceAbove - 20) + 'px';
                        currentMenu.style.overflowY = 'auto';
                    }
                } else {
                    // Dropdown: below button
                    currentMenu.classList.remove('dropup');
                    currentMenu.style.bottom = 'auto';
                    currentMenu.style.top = (btnRect.bottom + 6) + 'px';
                    if (spaceBelow < menuHeight + 12) {
                        currentMenu.style.maxHeight = Math.max(120, spaceBelow - 20) + 'px';
                        currentMenu.style.overflowY = 'auto';
                    }
                }

                currentMenu.style.right = rightPos + 'px';
                currentMenu.style.left = 'auto';
            }
        }

        // Close dropdown when clicking outside
        document.addEventListener('click', function(event) {
            if (!event.target.closest('.action-menu') && !event.target.closest('.action-dropdown')) {
                closeAllActionMenus();
            }
        });

        // Close dropdown with Escape key
        document.addEventListener('keydown', function(event) {
            if (event.key === 'Escape') {
                closeAllActionMenus();
            }
        });

        // Close dropdown on scroll (to prevent detached floating menu)
        window.addEventListener('scroll', function() {
            closeAllActionMenus();
        }, true);

        // Close dropdown on window resize
        window.addEventListener('resize', function() {
            closeAllActionMenus();
        });

        function openAdminAssignVehicleModal(orderId, orderNum, currentVehId, currentZoneId) {
            closeAllActionMenus();
            const modal = document.getElementById('modalAdminAssignVehicle');
            const inpId = document.getElementById('admin_modal_order_id');
            const lbl = document.getElementById('admin_modal_order_label');
            const selVeh = document.getElementById('admin_modal_vehicle_id');
            const hint = document.getElementById('admin_modal_hint');

            if (!modal || !inpId || !selVeh) return;

            inpId.value = orderId;
            if (lbl) lbl.textContent = "Order " + orderNum;
            selVeh.value = currentVehId || 0;

            // If unassigned and currentZoneId > 0, highlight zone vehicle
            if (!currentVehId && currentZoneId > 0) {
                for (let i = 0; i < selVeh.options.length; i++) {
                    const opt = selVeh.options[i];
                    if (parseInt(opt.getAttribute('data-zone-id')) === currentZoneId) {
                        selVeh.value = opt.value;
                        if (hint) {
                            hint.innerHTML = `<span style="color: #059669; font-weight: 600;"><i class='bx bx-check-circle'></i> Pre-selected dedicated vehicle for this zone.</span>`;
                        }
                        break;
                    }
                }
            } else if (hint) {
                hint.textContent = "Order will be linked to this vehicle and cases synced into vehicle storage.";
                hint.style.color = '#64748b';
            }

            modal.style.display = 'flex';
        }

        function closeAdminAssignVehicleModal() {
            const modal = document.getElementById('modalAdminAssignVehicle');
            if (modal) modal.style.display = 'none';
        }

        async function submitAdminAssignVehicle(e) {
            e.preventDefault();
            const form = document.getElementById('formAdminAssignVehicle');
            const btn = document.getElementById('admin_modal_submit_btn');
            if (!form) return;

            const formData = new FormData(form);
            const origHtml = btn.innerHTML;
            btn.innerHTML = `<i class='bx bx-loader-alt bx-spin'></i> Saving...`;
            btn.disabled = true;

            try {
                const res = await fetch('index.php', {
                    method: 'POST',
                    body: formData,
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                });
                const data = await res.json();
                if (data.success) {
                    closeAdminAssignVehicleModal();
                    // Trigger immediate poll to refresh rows seamlessly
                    if (typeof window.pollOrdersNow === 'function') {
                        window.pollOrdersNow();
                    } else {
                        window.location.reload();
                    }
                } else {
                    alert(data.error || data.message || 'Error updating vehicle assignment.');
                }
            } catch (err) {
                console.error(err);
                alert('Connection error while saving vehicle assignment.');
            } finally {
                btn.innerHTML = origHtml;
                btn.disabled = false;
            }
        }
    </script>

    <!-- Assign Delivery Vehicle Modal -->
    <div id="modalAdminAssignVehicle" class="modal-overlay" style="display: none; position: fixed; inset: 0; background: rgba(15, 23, 42, 0.6); z-index: 9999; align-items: center; justify-content: center; backdrop-filter: blur(2px);">
        <div style="background: #ffffff; border-radius: 12px; width: 100%; max-width: 460px; box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04); overflow: hidden; margin: 16px;">
            <div style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0; display: flex; align-items: center; justify-content: space-between; background: #f8fafc;">
                <div style="display: flex; align-items: center; gap: 8px;">
                    <i class='bx bxs-truck' style="color: #2563eb; font-size: 20px;"></i>
                    <h3 style="font-size: 15px; font-weight: 700; color: #0f172a; margin: 0;">Assign Delivery Vehicle</h3>
                </div>
                <button type="button" onclick="closeAdminAssignVehicleModal()" style="background: none; border: none; font-size: 20px; color: #94a3b8; cursor: pointer; line-height: 1;">&times;</button>
            </div>
            <form id="formAdminAssignVehicle" onsubmit="submitAdminAssignVehicle(event)" style="padding: 20px;">
                <input type="hidden" name="assign_vehicle" value="1">
                <input type="hidden" name="ajax" value="1">
                <input type="hidden" id="admin_modal_order_id" name="order_id" value="">

                <div style="margin-bottom: 14px;">
                    <label style="display: block; font-size: 12px; font-weight: 600; color: #64748b; margin-bottom: 4px;">Target Order:</label>
                    <div id="admin_modal_order_label" style="font-size: 14px; font-weight: 700; color: #1e293b;"></div>
                </div>

                <div style="margin-bottom: 16px;">
                    <label for="admin_modal_vehicle_id" style="display: block; font-size: 13px; font-weight: 600; color: #334155; margin-bottom: 6px;">Select Delivery Vehicle:</label>
                    <select id="admin_modal_vehicle_id" name="vehicle_id" class="form-control" style="width: 100%; padding: 9px 12px; border-radius: 8px; border: 1.5px solid #cbd5e1; font-size: 13px;">
                        <option value="0">-- None / Unassign Vehicle --</option>
                        <?php foreach ($all_vehicles as $veh): 
                            $vPlate = htmlspecialchars($veh['vehicle_number']);
                            $vModel = !empty($veh['vehicle_name']) ? ' (' . htmlspecialchars($veh['vehicle_name']) . ')' : '';
                            $vFixedZone = !empty($veh['zone_name']) ? ' — Zone: ' . htmlspecialchars($veh['zone_name']) : '';
                        ?>
                            <option value="<?= (int)$veh['id'] ?>" data-zone-id="<?= (int)($veh['zone_id'] ?? 0) ?>">
                                <?= $vPlate ?><?= $vModel ?><?= $vFixedZone ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <small id="admin_modal_hint" style="color: #64748b; font-size: 11px; display: block; margin-top: 5px;">
                        Order will be linked to this vehicle and cases synced into vehicle storage.
                    </small>
                </div>

                <div style="display: flex; justify-content: flex-end; gap: 8px; margin-top: 20px;">
                    <button type="button" onclick="closeAdminAssignVehicleModal()" style="padding: 8px 16px; border: 1px solid #cbd5e1; background: #fff; color: #475569; border-radius: 6px; font-weight: 600; font-size: 13px; cursor: pointer;">
                        Cancel
                    </button>
                    <button type="submit" id="admin_modal_submit_btn" style="padding: 8px 18px; border: none; background: #2563eb; color: #fff; border-radius: 6px; font-weight: 600; font-size: 13px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
                        <i class='bx bx-check'></i> Save Assignment
                    </button>
                </div>
            </form>
        </div>
    </div>
</body>
</html>
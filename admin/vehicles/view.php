<?php
/**
 * admin/vehicles/view.php
 * Dedicated Full-Page View for Vehicle Delivery Performance, Delivered Orders, and Financial Breakdowns.
 */
require_once dirname(__DIR__, 2) . '/config/config.php';
require_once dirname(__DIR__) . '/includes/auth_check.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/activity_logger.php';

date_default_timezone_set('Asia/Kolkata');

$admin_name   = htmlspecialchars($_SESSION['admin_name'] ?? 'Admin');
$current_page = "vehicles";

$vehicleId = (int)($_GET['id'] ?? $_GET['vehicle_id'] ?? 0);
if ($vehicleId <= 0) {
    header("Location: index.php");
    exit;
}

// --- FLASH MESSAGES ---
$success_msg = $_SESSION['success_message'] ?? null;
$error_msg   = $_SESSION['error_message'] ?? null;
unset($_SESSION['success_message'], $_SESSION['error_message']);

// --- POST ACTIONS (Form Submissions) ---
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = trim($_POST['action'] ?? '');

    // 1. LOAD CASES ONTO THIS VEHICLE
    if ($action === 'load_cases') {
        $vId      = (int)($_POST['vehicle_id'] ?? $vehicleId);
        $zId      = !empty($_POST['zone_id']) ? (int)$_POST['zone_id'] : null;
        $cases    = (int)($_POST['cases'] ?? 0);
        $shopName = trim($_POST['shop_name'] ?? '');
        $notes    = trim($_POST['notes'] ?? 'Manual Load');

        if ($vId <= 0) {
            $_SESSION['error_message'] = "Invalid vehicle ID.";
        } elseif ($cases <= 0) {
            $_SESSION['error_message'] = "Please enter a positive number of cases (at least 1 case).";
        } else {
            $ok = recordVehicleLoad($pdo, $vId, $zId, $cases, null, $notes, $shopName);
            if ($ok) {
                quickLog($pdo, 'update', 'vehicle', $vId, "Loaded {$cases} cases onto vehicle #{$vId}" . ($shopName ? " for {$shopName}" : ''));
                $_SESSION['success_message'] = "Successfully loaded {$cases} cases onto the vehicle" . ($shopName ? " for " . htmlspecialchars($shopName) : '') . ".";
            } else {
                $_SESSION['error_message'] = "Could not record vehicle load entry.";
            }
        }
        header("Location: view.php?" . http_build_query($_GET));
        exit;
    }

    // 2. UPDATE VEHICLE DETAILS
    if ($action === 'edit_vehicle') {
        $vId        = (int)($_POST['vehicle_id'] ?? $vehicleId);
        $vNumber    = strtoupper(trim($_POST['vehicle_number'] ?? ''));
        $vName      = trim($_POST['vehicle_name'] ?? '');
        $driverName = trim($_POST['driver_name'] ?? '');
        $phone      = trim($_POST['driver_phone'] ?? '');
        $zId        = !empty($_POST['zone_id']) ? (int)$_POST['zone_id'] : null;
        $capacity   = !empty($_POST['capacity_cases']) ? (int)$_POST['capacity_cases'] : 0;

        if ($vId > 0 && !empty($vNumber)) {
            $chk = $pdo->prepare("SELECT id FROM vehicles WHERE vehicle_number = ? AND id != ? LIMIT 1");
            $chk->execute([$vNumber, $vId]);
            if ($chk->fetch()) {
                $_SESSION['error_message'] = "Vehicle number '{$vNumber}' is already in use by another vehicle.";
            } else {
                $upd = $pdo->prepare("
                    UPDATE vehicles 
                    SET vehicle_number = ?, vehicle_name = ?, driver_name = ?, driver_phone = ?, zone_id = ?, capacity_cases = ? 
                    WHERE id = ?
                ");
                $upd->execute([$vNumber, $vName, $driverName, $phone, $zId, $capacity, $vId]);
                quickLog($pdo, 'update', 'vehicle', $vId, "Updated vehicle details for {$vNumber}");
                $_SESSION['success_message'] = "Vehicle profile updated successfully.";
            }
        }
        header("Location: view.php?" . http_build_query($_GET));
        exit;
    }

    // 3. UPDATE VEHICLE STATUS
    if ($action === 'update_status') {
        $vId    = (int)($_POST['vehicle_id'] ?? $vehicleId);
        $status = trim($_POST['status'] ?? '');
        $allowed = ['active', 'loading', 'dispatched', 'inactive'];

        if ($vId > 0 && in_array($status, $allowed)) {
            $stmt = $pdo->prepare("UPDATE vehicles SET status = ? WHERE id = ?");
            $stmt->execute([$status, $vId]);
            quickLog($pdo, 'update', 'vehicle', $vId, "Updated vehicle status to {$status}");
            $_SESSION['success_message'] = "Vehicle status updated to " . ucfirst($status) . ".";
        }
        header("Location: view.php?" . http_build_query($_GET));
        exit;
    }

    // 4. RESET TRIP LOAD
    if ($action === 'reset_load') {
        $vId = (int)($_POST['vehicle_id'] ?? $vehicleId);
        if ($vId > 0) {
            resetVehicleLoadRecord($pdo, $vId);
            quickLog($pdo, 'update', 'vehicle', $vId, "Cleared active trip load for vehicle #{$vId} (lifetime stats preserved)");
            $_SESSION['success_message'] = "Active trip load cleared for next trip. Delivery and load history preserved.";
        }
        header("Location: view.php?" . http_build_query($_GET));
        exit;
    }
}

// --- FILTERS & FETCH ---
$filterDate  = trim($_GET['date'] ?? 'all');
$fromDate    = trim($_GET['from_date'] ?? '');
$toDate      = trim($_GET['to_date'] ?? '');
$searchQuery = trim($_GET['search'] ?? '');

$validDate = function ($date) {
    if (empty($date)) return false;
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    return $d && $d->format('Y-m-d') === $date;
};

if (($fromDate !== '' && $validDate($fromDate)) || ($toDate !== '' && $validDate($toDate))) {
    $filterDate = 'custom';
}

if (!in_array($filterDate, ['all', 'today', 'yesterday', 'weekly', 'monthly', 'this_week', 'this_month', 'custom'])) {
    $filterDate = 'all';
}

if ($filterDate === 'custom') {
    if (!empty($fromDate) && !empty($toDate)) {
        if ($fromDate === $toDate) {
            $currentDateLabel = date('d M Y', strtotime($fromDate));
        } else {
            $currentDateLabel = date('d M Y', strtotime($fromDate)) . ' to ' . date('d M Y', strtotime($toDate));
        }
    } elseif (!empty($fromDate)) {
        $currentDateLabel = 'From ' . date('d M Y', strtotime($fromDate));
    } else {
        $currentDateLabel = 'Up to ' . date('d M Y', strtotime($toDate));
    }
} else {
    $dateLabels = [
        'all'        => 'All Time',
        'today'      => 'Today',
        'yesterday'  => 'Yesterday',
        'weekly'     => 'This Week',
        'this_week'  => 'This Week',
        'monthly'    => 'This Month',
        'this_month' => 'This Month'
    ];
    $currentDateLabel = $dateLabels[$filterDate] ?? 'All Time';
}

// Fetch comprehensive vehicle delivery & financial details
$detailsData = getVehicleDeliveredOrdersDetails($pdo, $vehicleId, $filterDate, $fromDate, $toDate, $searchQuery);

if (!$detailsData['success'] || empty($detailsData['vehicle'])) {
    $_SESSION['error_message'] = "Vehicle record not found.";
    header("Location: index.php");
    exit;
}

$vehicle = $detailsData['vehicle'];
$summary = $detailsData['summary'];
$orders  = $detailsData['orders'];

$page_title = "Vehicle " . ($vehicle['vehicle_number'] ?: "Details");

// Zones list for modals
$zonesStmt = $pdo->query("SELECT id, name, slug FROM zones ORDER BY name ASC");
$zonesList = $zonesStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

// Distinct shops list for loading modal
$allShopsList = function_exists('getAllShopNamesWithZones') ? getAllShopNamesWithZones($pdo) : [];

// Active trip load cases & yard zone breakdown for this vehicle
$activeLoadsStmt = $pdo->prepare("
    SELECT vl.zone_id, z.name as zone_name, SUM(vl.cases_loaded) as cases
    FROM vehicle_loads vl
    LEFT JOIN zones z ON vl.zone_id = z.id
    WHERE vl.vehicle_id = ? AND vl.is_active = 1
    GROUP BY vl.zone_id
");
$activeLoadsStmt->execute([$vehicleId]);
$activeZoneBreakdown = $activeLoadsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
$activeLoadedCases = 0;
foreach ($activeZoneBreakdown as $zb) {
    $activeLoadedCases += (int)$zb['cases'];
}

$capacity = (int)($vehicle['capacity_cases'] ?? 100);
$capacityPercent = $capacity > 0 ? min(100, round(($activeLoadedCases / $capacity) * 100)) : 0;

// Query loaded, delivered, and left cases per product (respecting active date filter) and Everyday Daily breakdown
$vProductsList = [];
$vDailyProductBreakdown = [];
$vAllProductsLookup = [];
try {
    $vProdStmt = $pdo->query("
        SELECT 
            product_id, 
            COALESCE(NULLIF(product_name, ''), name) as display_name,
            net_content, 
            net_content_unit
        FROM products 
        ORDER BY product_id ASC
        LIMIT 4
    ");
    $allProds = $vProdStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($allProds as $p) {
        $vAllProductsLookup[(int)$p['product_id']] = $p['display_name'];
    }

    $todayStr = date('Y-m-d');
    $yesterdayStr = date('Y-m-d', strtotime('-1 day'));
    $thisWeekStr = date('oW');
    $thisMonthStr = date('Y-m');

    // Helper: compute total loaded from remaining cases, stored initial_cases, and delivered cases
    // Respects stored initial_cases (only falls back to left + delivered if raw initial_cases is 0 / unset)
    $computeLoadedFromSnapshot = function (int $leftCases, int $rawInitialCases, int $deliveredCases): int {
        if ($rawInitialCases > 0) {
            return max($leftCases, $rawInitialCases, $leftCases === 0 ? $deliveredCases : 0);
        }
        if ($leftCases > 0) {
            return $leftCases + $deliveredCases;
        }
        return $deliveredCases;
    };

    // 1. Active storage loads currently on this vehicle (matches Zone Vehicle Management)
    $activeStorageStmt = $pdo->prepare("
        SELECT 
            vl.id,
            vl.product_id,
            vl.cases_loaded,
            COALESCE(vl.initial_cases, 0) AS initial_cases,
            DATE(vl.created_at) AS load_date,
            vl.created_at,
            vl.notes
        FROM vehicle_loads vl
        WHERE vl.vehicle_id = ?
          AND vl.is_active = 1
          AND vl.product_id IS NOT NULL
          AND vl.order_id IS NULL
        ORDER BY vl.created_at ASC, vl.id ASC
    ");
    $activeStorageStmt->execute([$vehicleId]);
    $activeStorageRows = $activeStorageStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $totalActiveCasesByProd = [];
    $todayActiveCasesByProd = [];
    $todayActiveInitialByProd = [];
    $carryoverActiveCasesByProd = [];
    $carryoverSourceDateByProd = [];
    $dayActiveStorage = [];
    $dayHasActive = [];
    $hasAnyActiveStorage = !empty($activeStorageRows);

    foreach ($activeStorageRows as $asr) {
        $pid = (int)$asr['product_id'];
        $d = $asr['load_date'] ?? '';
        $cs = (int)$asr['cases_loaded'];
        $init = (int)$asr['initial_cases'];

        $totalActiveCasesByProd[$pid] = ($totalActiveCasesByProd[$pid] ?? 0) + $cs;

        if ($d !== '') {
            $dayHasActive[$d] = true;
            if (!isset($dayActiveStorage[$d][$pid])) {
                $dayActiveStorage[$d][$pid] = ['cases' => 0, 'initial' => 0];
            }
            $dayActiveStorage[$d][$pid]['cases'] += $cs;
            $dayActiveStorage[$d][$pid]['initial'] += $init;

            if ($d === $todayStr) {
                $todayActiveCasesByProd[$pid] = ($todayActiveCasesByProd[$pid] ?? 0) + $cs;
                $todayActiveInitialByProd[$pid] = ($todayActiveInitialByProd[$pid] ?? 0) + $init;
            } elseif ($d < $todayStr) {
                $carryoverActiveCasesByProd[$pid] = ($carryoverActiveCasesByProd[$pid] ?? 0) + $cs;
                if (!isset($carryoverSourceDateByProd[$pid]) || $d > $carryoverSourceDateByProd[$pid]) {
                    $carryoverSourceDateByProd[$pid] = $d;
                }
            }
        }
    }

    // Active assigned undelivered order cases on this vehicle
    $activeOrdersProdStmt = $pdo->prepare("
        SELECT 
            COALESCE(oi.product_id, o.product_id) AS product_id,
            COALESCE(SUM(COALESCE(oi.quantity, o.quantity, 1)), 0) AS order_cases
        FROM orders o
        LEFT JOIN order_items oi ON o.order_id = oi.order_id
        WHERE o.vehicle_id = ?
          AND o.status NOT IN ('delivered', 'cancelled')
          AND COALESCE(oi.product_id, o.product_id) IS NOT NULL
        GROUP BY COALESCE(oi.product_id, o.product_id)
    ");
    $activeOrdersProdStmt->execute([$vehicleId]);
    $activeOrderProdRows = $activeOrdersProdStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $activeOrderCasesByProd = [];
    foreach ($activeOrderProdRows as $aor) {
        $pid = (int)$aor['product_id'];
        $activeOrderCasesByProd[$pid] = (int)$aor['order_cases'];
    }
    $hasAnyActiveOrders = !empty($activeOrderCasesByProd);

    // 2. Daily delivered orders summary (orders, sales, cash) and per-product delivered quantities
    $dailyItemsStmt = $pdo->prepare("
        SELECT 
            DATE(COALESCE(r.created_at, o.updated_at, o.created_at)) as delivery_date,
            COUNT(DISTINCT o.order_id) as day_orders,
            oi.product_id,
            COALESCE(SUM(oi.quantity), 0) as cases,
            COALESCE(SUM(o.total_amount), 0) as day_sales,
            COALESCE(SUM(r.cash_amount), 0) as day_cash
        FROM orders o
        LEFT JOIN receipts r ON o.order_id = r.order_id
        JOIN order_items oi ON o.order_id = oi.order_id
        WHERE o.vehicle_id = ? 
          AND o.status = 'delivered'
        GROUP BY delivery_date, oi.product_id
        ORDER BY delivery_date DESC
    ");
    $dailyItemsStmt->execute([$vehicleId]);
    $dItemsRows = $dailyItemsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $dailyLegacyStmt = $pdo->prepare("
        SELECT 
            DATE(COALESCE(r.created_at, o.updated_at, o.created_at)) as delivery_date,
            COUNT(DISTINCT o.order_id) as day_orders,
            o.product_id,
            COALESCE(SUM(COALESCE(o.quantity, 1)), 0) as cases,
            COALESCE(SUM(o.total_amount), 0) as day_sales,
            COALESCE(SUM(r.cash_amount), 0) as day_cash
        FROM orders o
        LEFT JOIN receipts r ON o.order_id = r.order_id
        WHERE o.vehicle_id = ? 
          AND o.status = 'delivered'
          AND o.product_id IS NOT NULL
          AND NOT EXISTS (SELECT 1 FROM order_items oi WHERE oi.order_id = o.order_id)
        GROUP BY delivery_date, o.product_id
        ORDER BY delivery_date DESC
    ");
    $dailyLegacyStmt->execute([$vehicleId]);
    $dLegacyRows = $dailyLegacyStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    // Delivery timestamps per (date, product_id) to reconcile closed-day remaining stock when emptied to 0
    $deliveryEventsStmt = $pdo->prepare("
        SELECT 
            DATE(COALESCE(r.created_at, o.updated_at, o.created_at)) AS delivery_date,
            COALESCE(r.created_at, o.updated_at, o.created_at) AS delivery_ts,
            oi.product_id,
            COALESCE(oi.quantity, 0) AS cases
        FROM orders o
        LEFT JOIN receipts r ON o.order_id = r.order_id
        JOIN order_items oi ON o.order_id = oi.order_id
        WHERE o.vehicle_id = ?
          AND o.status = 'delivered'
        UNION ALL
        SELECT 
            DATE(COALESCE(r.created_at, o.updated_at, o.created_at)) AS delivery_date,
            COALESCE(r.created_at, o.updated_at, o.created_at) AS delivery_ts,
            o.product_id,
            COALESCE(o.quantity, 1) AS cases
        FROM orders o
        LEFT JOIN receipts r ON o.order_id = r.order_id
        WHERE o.vehicle_id = ?
          AND o.status = 'delivered'
          AND o.product_id IS NOT NULL
          AND NOT EXISTS (SELECT 1 FROM order_items oi WHERE oi.order_id = o.order_id)
    ");
    $deliveryEventsStmt->execute([$vehicleId, $vehicleId]);
    $deliveryEventRows = $deliveryEventsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $deliveryEventsByDayProd = [];
    foreach ($deliveryEventRows as $ev) {
        $d = $ev['delivery_date'] ?? '';
        $pid = (int)($ev['product_id'] ?? 0);
        if ($d !== '' && $pid > 0) {
            $deliveryEventsByDayProd[$d][$pid][] = [
                'ts'    => $ev['delivery_ts'],
                'cases' => (int)$ev['cases']
            ];
        }
    }

    // 3. Storage snapshots per (date, product_id) from vehicle_loads (latest snapshot per day handles resets & edits)
    $allStorageStmt = $pdo->prepare("
        SELECT 
            DATE(vl.created_at) AS load_date,
            vl.product_id,
            vl.cases_loaded,
            COALESCE(vl.initial_cases, 0) AS initial_cases,
            vl.notes,
            vl.created_at,
            vl.id
        FROM vehicle_loads vl
        WHERE vl.vehicle_id = ?
          AND vl.product_id IS NOT NULL
          AND vl.order_id IS NULL
        ORDER BY vl.created_at ASC, vl.id ASC
    ");
    $allStorageStmt->execute([$vehicleId]);
    $allStorageRows = $allStorageStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    // For each (date, product_id), track the latest batch timestamp, cases_loaded, initial_cases, and whether a remaining snapshot occurred before any fresh load
    $dayLastStorage = [];
    $dayNewLoadCases = [];
    $dayFirstWasRemaining = [];
    foreach ($allStorageRows as $sr) {
        $d = $sr['load_date'] ?? '';
        $pid = (int)($sr['product_id'] ?? 0);
        if ($d === '' || $pid <= 0) continue;

        $ts = $sr['created_at'];
        $cs = (int)$sr['cases_loaded'];
        $init = (int)$sr['initial_cases'];
        $notes = (string)($sr['notes'] ?? '');
        $isRemainingNote = (stripos($notes, 'Vehicle Storage: Remaining') === 0);

        if (!isset($dayFirstWasRemaining[$d][$pid])) {
            $dayFirstWasRemaining[$d][$pid] = $isRemainingNote;
        }
        if (!$isRemainingNote && stripos($notes, 'Restocked ') !== 0) {
            $dayNewLoadCases[$d][$pid] = ($dayNewLoadCases[$d][$pid] ?? 0) + $init;
        }

        if (!isset($dayLastStorage[$d][$pid]) || $ts > $dayLastStorage[$d][$pid]['ts']) {
            $dayLastStorage[$d][$pid] = [
                'ts'      => $ts,
                'cases'   => $cs,
                'initial' => $init
            ];
        } elseif ($ts === $dayLastStorage[$d][$pid]['ts']) {
            if ($isRemainingNote || stripos($notes, 'Restocked ') === 0) {
                $dayLastStorage[$d][$pid] = [
                    'ts'      => $ts,
                    'cases'   => $cs,
                    'initial' => $init
                ];
            } else {
                $dayLastStorage[$d][$pid]['cases'] += $cs;
                $dayLastStorage[$d][$pid]['initial'] += $init;
            }
        }
    }

    // 4. Build unified Everyday Daily Breakdown ($vDailyProductBreakdown)
    foreach (array_merge($dItemsRows, $dLegacyRows) as $row) {
        $d = $row['delivery_date'];
        if (empty($d)) continue;

        if (!isset($vDailyProductBreakdown[$d])) {
            $vDailyProductBreakdown[$d] = [
                'date'              => $d,
                'orders'            => (int)$row['day_orders'],
                'sales'             => (float)$row['day_sales'],
                'cash'              => (float)$row['day_cash'],
                'products'          => [],
                'loaded_products'   => [],
                'left_products'     => [],
                'carryover_from'    => [],
                'total_cases'       => 0,
                'total_loaded'      => 0,
                'total_left'        => 0
            ];
        }

        $pId = (int)$row['product_id'];
        $cases = (int)$row['cases'];
        $vDailyProductBreakdown[$d]['products'][$pId] = ($vDailyProductBreakdown[$d]['products'][$pId] ?? 0) + $cases;
        $vDailyProductBreakdown[$d]['total_cases'] += $cases;
    }

    // Ensure every date with storage loads, and Today (when vehicle has active loads/carryover), exists in $vDailyProductBreakdown
    $loadDatesToInclude = array_keys($dayLastStorage);
    if ($hasAnyActiveStorage || $hasAnyActiveOrders) {
        $loadDatesToInclude[] = $todayStr;
    }
    foreach (array_unique($loadDatesToInclude) as $d) {
        if (empty($d)) continue;
        if (!isset($vDailyProductBreakdown[$d])) {
            $vDailyProductBreakdown[$d] = [
                'date'              => $d,
                'orders'            => 0,
                'sales'             => 0.0,
                'cash'              => 0.0,
                'products'          => [],
                'loaded_products'   => [],
                'left_products'     => [],
                'carryover_from'    => [],
                'total_cases'       => 0,
                'total_loaded'      => 0,
                'total_left'        => 0
            ];
        }
    }

    // Sort chronologically (oldest first) so each day can accurately reference prior day's remaining carryover
    ksort($vDailyProductBreakdown);

    $prevDayLeftByProd = [];
    $prevDayDateByProd = [];

    foreach ($vDailyProductBreakdown as $d => &$dayData) {
        $isToday = ($d === $todayStr);
        $hasActiveOnThisDate = !empty($dayHasActive[$d]);

        $allPids = array_unique(array_merge(
            array_keys($vAllProductsLookup),
            array_keys($dayData['products']),
            array_keys($dayLastStorage[$d] ?? []),
            $hasActiveOnThisDate ? array_keys($dayActiveStorage[$d] ?? []) : [],
            $isToday ? array_keys($totalActiveCasesByProd) : [],
            $isToday ? array_keys($activeOrderCasesByProd) : []
        ));

        $dayTotalLoaded = 0;
        $dayTotalLeft = 0;

        foreach ($allPids as $pid) {
            $delivered = (int)($dayData['products'][$pid] ?? 0);
            $carryoverQty = 0;
            $carryoverSrcDate = null;

            if ($isToday && ($hasAnyActiveStorage || $hasAnyActiveOrders)) {
                // Today's active remaining stock includes yesterday's active remaining carryover + any new loads added today
                $orderActive = (int)($activeOrderCasesByProd[$pid] ?? 0);
                $left = (int)($totalActiveCasesByProd[$pid] ?? 0) + $orderActive;
                $carryActive = (int)($carryoverActiveCasesByProd[$pid] ?? 0);
                $todayActCases = (int)($todayActiveCasesByProd[$pid] ?? 0);
                $todayActInit = (int)($todayActiveInitialByProd[$pid] ?? 0);

                if ($carryActive > 0) {
                    // Yesterday's active load carried directly into today (no delivery has replaced the carryover row yet)
                    $carryoverQty = $carryActive;
                    $carryoverSrcDate = $carryoverSourceDateByProd[$pid] ?? ($prevDayDateByProd[$pid] ?? null);
                    $todayAddedLoaded = ($todayActCases > 0 || $todayActInit > 0)
                        ? $computeLoadedFromSnapshot($todayActCases, $todayActInit, $delivered)
                        : $delivered;
                    $loaded = $carryActive + $todayAddedLoaded + $orderActive;
                } else {
                    // Check if a prior day's remaining stock carried over into today's deliveries
                    $prevLeft = (int)($prevDayLeftByProd[$pid] ?? 0);
                    $todayFreshLoaded = (int)($dayNewLoadCases[$d][$pid] ?? 0);
                    $startedFromRemaining = !empty($dayFirstWasRemaining[$d][$pid]);
                    $carriedIntoDelivery = ($prevLeft > 0) && (
                        $startedFromRemaining ||
                        ($delivered > 0 && $todayActInit > $todayFreshLoaded && ($left + $delivered) >= $prevLeft) ||
                        ($delivered > 0 && $left === 0 && $todayFreshLoaded === 0)
                    );

                    if ($carriedIntoDelivery) {
                        $carryoverQty = min($prevLeft, $left + $delivered);
                        $carryoverSrcDate = $prevDayDateByProd[$pid] ?? null;
                        $loaded = $computeLoadedFromSnapshot($left, $todayActInit + $orderActive, $delivered);
                    } else {
                        $loaded = $computeLoadedFromSnapshot($left, $todayActInit + $orderActive, $delivered);
                    }
                }
            } elseif ($hasActiveOnThisDate && isset($dayActiveStorage[$d][$pid])) {
                // Past day whose load row is still active (e.g. Yesterday before today's deliveries)
                $cLoaded = (int)$dayActiveStorage[$d][$pid]['cases'];
                $iLoaded = (int)$dayActiveStorage[$d][$pid]['initial'];
                $left = $cLoaded;
                $loaded = $computeLoadedFromSnapshot($left, $iLoaded, $delivered);
            } elseif (isset($dayLastStorage[$d][$pid])) {
                // Closed / past day snapshot
                $lastCases = (int)$dayLastStorage[$d][$pid]['cases'];
                $lastInitial = (int)$dayLastStorage[$d][$pid]['initial'];
                $lastTs = $dayLastStorage[$d][$pid]['ts'];
                $delivAfterLast = 0;
                foreach ($deliveryEventsByDayProd[$d][$pid] ?? [] as $ev) {
                    if ($ev['ts'] > $lastTs) {
                        $delivAfterLast += (int)$ev['cases'];
                    }
                }
                $left = max(0, $lastCases - $delivAfterLast);

                // If prior day's leftover carried into this closed day's first delivery, track carryover and respect initial_cases
                $prevLeft = (int)($prevDayLeftByProd[$pid] ?? 0);
                $startedFromRemaining = !empty($dayFirstWasRemaining[$d][$pid]);
                if ($prevLeft > 0 && $startedFromRemaining) {
                    $carryoverQty = min($prevLeft, $left + $delivered);
                    $carryoverSrcDate = $prevDayDateByProd[$pid] ?? null;
                }
                $loaded = $computeLoadedFromSnapshot($left, $lastInitial, $delivered);
            } else {
                $prevLeft = (int)($prevDayLeftByProd[$pid] ?? 0);
                if ($prevLeft > 0 && $delivered > 0) {
                    $carryoverQty = min($prevLeft, $delivered);
                    $carryoverSrcDate = $prevDayDateByProd[$pid] ?? null;
                }
                $left = 0;
                $loaded = $delivered;
            }

            if ($loaded > 0 || $delivered > 0 || $left > 0) {
                $dayData['loaded_products'][$pid] = $loaded;
                $dayData['left_products'][$pid] = $left;
            }
            if ($carryoverQty > 0 && $carryoverSrcDate !== null) {
                $dayData['carryover_from'][$pid] = [
                    'qty'       => $carryoverQty,
                    'prev_left' => (int)($prevDayLeftByProd[$pid] ?? $carryoverQty),
                    'date'      => $carryoverSrcDate
                ];
            }

            $dayTotalLoaded += $loaded;
            $dayTotalLeft += $left;

            if ($left > 0) {
                $prevDayLeftByProd[$pid] = $left;
                $prevDayDateByProd[$pid] = $d;
            } elseif ($delivered > 0 || isset($dayLastStorage[$d][$pid])) {
                $prevDayLeftByProd[$pid] = 0;
                $prevDayDateByProd[$pid] = $d;
            }
        }

        $dayData['total_loaded'] = $dayTotalLoaded;
        $dayData['total_left'] = $dayTotalLeft;
    }
    unset($dayData);

    // 5. Aggregate Hero Product Cards ($vProductsList) from daily breakdown using the active date filter
    $matchesActiveFilter = function (string $dDate) use ($filterDate, $fromDate, $toDate, $todayStr, $yesterdayStr, $thisWeekStr, $thisMonthStr): bool {
        if ($filterDate === 'custom' || (!empty($fromDate) || !empty($toDate))) {
            if (!empty($fromDate) && $dDate < $fromDate) return false;
            if (!empty($toDate) && $dDate > $toDate) return false;
            return true;
        }
        if ($filterDate === 'today') {
            return $dDate === $todayStr;
        }
        if ($filterDate === 'yesterday') {
            return $dDate === $yesterdayStr;
        }
        if ($filterDate === 'weekly' || $filterDate === 'this_week') {
            return date('oW', strtotime($dDate)) === $thisWeekStr;
        }
        if ($filterDate === 'monthly' || $filterDate === 'this_month') {
            return date('Y-m', strtotime($dDate)) === $thisMonthStr;
        }
        return true; // 'all'
    };

    $filteredDeliveredByProd = [];
    $filteredLoadedByProd = [];
    $filteredLeftByProd = [];
    $lifetimeDeliveredByProd = [];
    $lifetimeLoadedByProd = [];
    $lifetimeLeftByProd = [];

    // Aggregate in chronological order so carryover between days inside the same range is not double-counted
    $filteredDatesSet = [];
    foreach ($vDailyProductBreakdown as $dDate => $dayData) {
        if ($matchesActiveFilter($dDate)) {
            $filteredDatesSet[$dDate] = true;
        }
    }

    foreach ($vDailyProductBreakdown as $dDate => $dayData) {
        $inFilter = isset($filteredDatesSet[$dDate]);
        $dayPids = array_unique(array_merge(
            array_keys($dayData['products']),
            array_keys($dayData['loaded_products']),
            array_keys($dayData['left_products'])
        ));

        foreach ($dayPids as $pid) {
            $del = (int)($dayData['products'][$pid] ?? 0);
            $lod = (int)($dayData['loaded_products'][$pid] ?? 0);
            $lft = (int)($dayData['left_products'][$pid] ?? 0);
            $coInfo = $dayData['carryover_from'][$pid] ?? null;
            $coQty = $coInfo ? (int)$coInfo['qty'] : 0;
            $coPrevLeft = $coInfo ? (int)($coInfo['prev_left'] ?? $coQty) : 0;
            $coSrcDate = $coInfo ? (string)$coInfo['date'] : '';

            // Lifetime (All Time): subtract carryover when source day is already in $vDailyProductBreakdown
            $lifeHasSrc = ($coQty > 0 && isset($vDailyProductBreakdown[$coSrcDate]));
            $lifeCo = $lifeHasSrc ? $coQty : 0;
            $lifeLeftCo = $lifeHasSrc ? $coPrevLeft : 0;
            $lifetimeDeliveredByProd[$pid] = ($lifetimeDeliveredByProd[$pid] ?? 0) + $del;
            $lifetimeLoadedByProd[$pid] = ($lifetimeLoadedByProd[$pid] ?? 0) + max(0, $lod - $lifeCo);
            $lifetimeLeftByProd[$pid] = max(0, ($lifetimeLeftByProd[$pid] ?? 0) + $lft - $lifeLeftCo);

            if ($inFilter) {
                // Filtered period: subtract carryover only if the source day is ALSO inside the same filtered period
                $filtHasSrc = ($coQty > 0 && isset($filteredDatesSet[$coSrcDate]));
                $filtCo = $filtHasSrc ? $coQty : 0;
                $filtLeftCo = $filtHasSrc ? $coPrevLeft : 0;
                $filteredDeliveredByProd[$pid] = ($filteredDeliveredByProd[$pid] ?? 0) + $del;
                $filteredLoadedByProd[$pid] = ($filteredLoadedByProd[$pid] ?? 0) + max(0, $lod - $filtCo);
                $filteredLeftByProd[$pid] = max(0, ($filteredLeftByProd[$pid] ?? 0) + $lft - $filtLeftCo);
            }
        }
    }

    // Reverse sort for newest-first display in Everyday Breakdown table
    krsort($vDailyProductBreakdown);

    foreach ($allProds as $p) {
        $pId = (int)$p['product_id'];
        $vProductsList[] = [
            'product_id'            => $pId,
            'name'                  => $p['display_name'],
            'net_content'           => $p['net_content'],
            'unit'                  => $p['net_content_unit'],
            'total_cases'           => (int)($filteredDeliveredByProd[$pId] ?? 0),
            'loaded_cases'          => (int)($filteredLoadedByProd[$pId] ?? 0),
            'left_cases'            => (int)($filteredLeftByProd[$pId] ?? 0),
            'lifetime_cases'        => (int)($lifetimeDeliveredByProd[$pId] ?? 0),
            'lifetime_loaded_cases' => (int)($lifetimeLoadedByProd[$pId] ?? 0),
            'lifetime_left_cases'   => (int)($lifetimeLeftByProd[$pId] ?? 0)
        ];
    }

} catch (Exception $e) {
    error_log("Error fetching vehicle product delivery totals: " . $e->getMessage());
}

// URL builder helper for maintaining filter state
if (!function_exists('buildViewFilterUrl')) {
function buildViewFilterUrl(array $overrides = []): string {
    global $vehicleId;
    $params = [
        'id'        => $vehicleId,
        'date'      => $_GET['date'] ?? 'all',
        'from_date' => $_GET['from_date'] ?? '',
        'to_date'   => $_GET['to_date'] ?? '',
        'search'    => $_GET['search'] ?? ''
    ];
    $merged = array_merge($params, $overrides);
    // If setting a preset date, clear custom dates
    if (isset($overrides['date']) && $overrides['date'] !== 'custom') {
        $merged['from_date'] = '';
        $merged['to_date']   = '';
    }
    if (!empty($merged['from_date']) || !empty($merged['to_date'])) {
        $merged['date'] = 'custom';
    }
    $queryParts = [];
    foreach ($merged as $k => $v) {
        if ($v !== '' && $v !== null && !($k === 'date' && $v === 'all')) {
            $queryParts[$k] = $v;
        }
    }
    return 'view.php?' . http_build_query($queryParts);
}
}

// Clean phone for whatsapp & call
$cleanPhone = preg_replace('/[^0-9]/', '', $vehicle['driver_phone'] ?? '');
if (strlen($cleanPhone) === 10) {
    $whatsappPhone = '91' . $cleanPhone;
} else {
    $whatsappPhone = $cleanPhone;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($vehicle['vehicle_number']) ?> - Delivery Details - Liyas Admin</title>
    <link rel="icon" type="image/jpeg" href="../../assets/images/logo/logo-bg.jpg">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="../assets/css/prody-admin.css">
    <style>
        body {
            font-family: 'Plus Jakarta Sans', 'Poppins', sans-serif;
            background: #f8fafc;
            color: #0f172a;
        }

        /* Top Breadcrumb & Actions Bar */
        .v-page-header {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 1.25rem 1.5rem;
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.03);
        }
        .v-breadcrumb-nav {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 13px;
            color: #64748b;
            margin-bottom: 4px;
        }
        .v-breadcrumb-nav a {
            color: #2563eb;
            text-decoration: none;
            font-weight: 600;
        }
        .v-breadcrumb-nav a:hover {
            text-decoration: underline;
        }
        .v-page-title-box h1 {
            font-size: 22px;
            font-weight: 800;
            color: #0f172a;
            margin: 0;
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .v-header-btns {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        /* Buttons */
        .btn-v-primary {
            background: #2563eb;
            color: #ffffff;
            border: none;
            padding: 8px 16px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            cursor: pointer;
            text-decoration: none;
            transition: background 0.15s ease;
        }
        .btn-v-primary:hover { background: #1d4ed8; color: #ffffff; }

        .btn-v-secondary {
            background: #ffffff;
            color: #334155;
            border: 1px solid #cbd5e1;
            padding: 8px 14px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            cursor: pointer;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .btn-v-secondary:hover {
            background: #f1f5f9;
            border-color: #94a3b8;
            color: #0f172a;
        }

        .btn-v-danger {
            background: #fff;
            color: #dc2626;
            border: 1px solid #fca5a5;
            padding: 8px 14px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            cursor: pointer;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .btn-v-danger:hover {
            background: #fee2e2;
            border-color: #f87171;
            color: #b91c1c;
        }

        /* Vehicle Profile Hero Card */
        .v-hero-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 1.5rem;
            margin-bottom: 1.5rem;
            box-shadow: 0 1px 3px rgba(0,0,0,0.03);
            display: grid;
            grid-template-columns: auto 1fr auto;
            gap: 24px;
            align-items: center;
        }
        @media (max-width: 900px) {
            .v-hero-card {
                grid-template-columns: 1fr;
                gap: 16px;
            }
        }
        .v-plate-badge-lg {
            background: #0f172a;
            color: #f8fafc;
            border: 2px solid #334155;
            padding: 4px 10px;
            border-radius: 10px;
            font-family: monospace, sans-serif;
            font-size: 24px;
            font-weight: 800;
            letter-spacing: 2px;
            display: inline-flex;
            align-items: center;
            gap: 10px;
            box-shadow: inset 0 2px 4px rgba(0,0,0,0.4);
            white-space: nowrap;
        }
        .v-hero-info {
            display: flex;
            flex-direction: column;
            gap: 6px;
        }
        .v-hero-title {
            font-size: 20px;
            font-weight: 800;
            color: #0f172a;
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .v-hero-meta {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 14px;
            font-size: 13px;
            color: #475569;
        }
        .v-hero-meta-item {
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .v-hero-meta-item strong {
            color: #0f172a;
        }

        /* Four Product Delivered Cases Boxes in Hero Banner */
        .v-hero-right-col {
            display: flex;
            flex-direction: column;
            gap: 10px;
            align-items: center;
        }
        /* Everyday Product Deliveries & Hero Filter Styles */
        .v-hero-prod-header {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 100%;
            margin-bottom: 6px;
            gap: 8px;
            flex-wrap: wrap;
        }
        .v-hero-prod-header-title {
            font-size: 11px;
            font-weight: 700;
            color: #475569;
            display: flex;
            align-items: center;
            gap: 5px;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }
        .v-prod-date-badge {
            background: #eff6ff;
            color: #2563eb;
            border: 1px solid #bfdbfe;
            padding: 1px 6px;
            border-radius: 4px;
            font-size: 10.5px;
            font-weight: 700;
            text-transform: none;
        }
        .v-hero-prod-quick-filters {
            display: flex;
            align-items: center;
            gap: 4px;
            flex-wrap: wrap;
        }
        .v-prod-filter-btn {
            font-size: 11px;
            font-weight: 600;
            padding: 2px 7px;
            border-radius: 5px;
            border: 1px solid #cbd5e1;
            background: #ffffff;
            color: #475569;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .v-prod-filter-btn:hover {
            background: #f1f5f9;
            border-color: #94a3b8;
            color: #0f172a;
        }
        .v-prod-filter-btn.active {
            background: #2563eb;
            border-color: #2563eb;
            color: #ffffff;
            font-weight: 700;
        }
        .v-prod-day-picker {
            font-size: 11px;
            padding: 2px 5px;
            border-radius: 5px;
            border: 1px solid #cbd5e1;
            background: #ffffff;
            color: #334155;
            outline: none;
        }

        /* Everyday Daily Breakdown Card */
        .v-daily-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            margin-bottom: 1.5rem;
            box-shadow: 0 1px 3px rgba(0,0,0,0.03);
            overflow: hidden;
        }
        .v-daily-header {
            padding: 14px 18px;
            border-bottom: 1px solid #f1f5f9;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            background: #f8fafc;
        }
        .v-daily-title {
            font-size: 14.5px;
            font-weight: 800;
            color: #0f172a;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .v-daily-subtitle {
            font-size: 12px;
            color: #64748b;
            margin-top: 2px;
        }
        .v-daily-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 12.5px;
        }
        .v-daily-table th {
            background: #f8fafc;
            color: #475569;
            font-weight: 700;
            padding: 10px 14px;
            text-align: left;
            border-bottom: 1.5px solid #e2e8f0;
            white-space: nowrap;
        }
        .v-daily-table td {
            padding: 10px 14px;
            border-bottom: 1px solid #f1f5f9;
            color: #1e293b;
            vertical-align: middle;
        }
        .v-daily-table tr:hover {
            background: #f8fafc;
        }
        .v-prod-cases-badge {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            font-weight: 700;
            padding: 2px 7px;
            border-radius: 6px;
            font-size: 12px;
        }
        .v-btn-filter-day {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 11px;
            font-weight: 700;
            padding: 4px 10px;
            border-radius: 6px;
            border: 1px solid #bfdbfe;
            background: #eff6ff;
            color: #2563eb;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .v-btn-filter-day:hover {
            background: #2563eb;
            color: #ffffff;
            border-color: #2563eb;
        }

        .v-hero-prod-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(110px, 1fr));
            gap: 12px;
        }
        .v-prod-metric-box {
            background: #ffffff;
            border: 1.5px solid #e2e8f0;
            border-radius: 10px;
            padding: 8px 10px;
            min-width: 110px;
            text-align: center;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            box-shadow: 0 1px 2px rgba(0,0,0,0.03);
            transition: all 0.15s ease;
        }
        .v-prod-metric-box:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 10px rgba(0,0,0,0.06);
        }
        .v-prod-metric-title {
            font-size: 11.5px;
            font-weight: 800;
            letter-spacing: 0.3px;
            display: flex;
            align-items: center;
            gap: 4px;
            margin-bottom: 4px;
            white-space: nowrap;
        }
        .v-prod-metric-count {
            display: flex;
            align-items: baseline;
            gap: 3px;
            line-height: 1.1;
        }
        .v-prod-metric-pair {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            line-height: 1.1;
            margin: 2px 0;
        }
        .v-prod-stat-item {
            display: flex;
            flex-direction: column;
            align-items: center;
        }
        .v-prod-stat-val {
            font-size: 17px;
            font-weight: 800;
            color: #0f172a;
            line-height: 1.1;
        }
        .v-prod-stat-lbl {
            font-size: 8.5px;
            font-weight: 700;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            margin-top: 1px;
        }
        .v-prod-stat-sep {
            font-size: 15px;
            font-weight: 700;
            color: #cbd5e1;
            margin-top: -8px;
        }
        .v-prod-metric-num {
            font-size: 19px;
            font-weight: 800;
            color: #0f172a;
        }
        .v-prod-metric-unit {
            font-size: 11px;
            font-weight: 700;
            color: #64748b;
        }
        .v-prod-metric-sub {
            font-size: 9.5px;
            font-weight: 700;
            color: #475569;
            margin-top: 4px;
            padding-top: 3px;
            border-top: 1px dashed rgba(100, 116, 139, 0.25);
            width: 100%;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            white-space: nowrap;
        }
        .v-daily-cell-stack {
            display: inline-flex;
            flex-direction: column;
            align-items: center;
            gap: 2px;
        }
        .v-daily-left-pill {
            font-size: 10px;
            font-weight: 700;
            padding: 1px 6px;
            border-radius: 4px;
            background: #fef3c7;
            color: #b45309;
            border: 1px solid #fde68a;
            white-space: nowrap;
        }
        .v-daily-left-pill.zero {
            background: #f1f5f9;
            color: #64748b;
            border-color: #e2e8f0;
        }

        @media (max-width: 1200px) {
            /* Everyday Product Deliveries & Hero Filter Styles */
        .v-hero-prod-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            width: 100%;
            margin-bottom: 6px;
            gap: 8px;
            flex-wrap: wrap;
        }
        .v-hero-prod-header-title {
            font-size: 11px;
            font-weight: 700;
            color: #475569;
            display: flex;
            align-items: center;
            gap: 5px;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }
        .v-prod-date-badge {
            background: #eff6ff;
            color: #2563eb;
            border: 1px solid #bfdbfe;
            padding: 1px 6px;
            border-radius: 4px;
            font-size: 10.5px;
            font-weight: 700;
            text-transform: none;
        }
        .v-hero-prod-quick-filters {
            display: flex;
            align-items: center;
            gap: 4px;
            flex-wrap: wrap;
        }
        .v-prod-filter-btn {
            font-size: 11px;
            font-weight: 600;
            padding: 2px 7px;
            border-radius: 5px;
            border: 1px solid #cbd5e1;
            background: #ffffff;
            color: #475569;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .v-prod-filter-btn:hover {
            background: #f1f5f9;
            border-color: #94a3b8;
            color: #0f172a;
        }
        .v-prod-filter-btn.active {
            background: #2563eb;
            border-color: #2563eb;
            color: #ffffff;
            font-weight: 700;
        }
        .v-prod-day-picker {
            font-size: 11px;
            padding: 2px 5px;
            border-radius: 5px;
            border: 1px solid #cbd5e1;
            background: #ffffff;
            color: #334155;
            outline: none;
        }

        /* Everyday Daily Breakdown Card */
        .v-daily-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            margin-bottom: 1.5rem;
            box-shadow: 0 1px 3px rgba(0,0,0,0.03);
            overflow: hidden;
        }
        .v-daily-header {
            padding: 14px 18px;
            border-bottom: 1px solid #f1f5f9;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            background: #f8fafc;
        }
        .v-daily-title {
            font-size: 14.5px;
            font-weight: 800;
            color: #0f172a;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .v-daily-subtitle {
            font-size: 12px;
            color: #64748b;
            margin-top: 2px;
        }
        .v-daily-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 12.5px;
        }
        .v-daily-table th {
            background: #f8fafc;
            color: #475569;
            font-weight: 700;
            padding: 10px 14px;
            text-align: left;
            border-bottom: 1.5px solid #e2e8f0;
            white-space: nowrap;
        }
        .v-daily-table td {
            padding: 10px 14px;
            border-bottom: 1px solid #f1f5f9;
            color: #1e293b;
            vertical-align: middle;
        }
        .v-daily-table tr:hover {
            background: #f8fafc;
        }
        .v-prod-cases-badge {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            font-weight: 700;
            padding: 2px 7px;
            border-radius: 6px;
            font-size: 12px;
        }
        .v-btn-filter-day {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 11px;
            font-weight: 700;
            padding: 4px 10px;
            border-radius: 6px;
            border: 1px solid #bfdbfe;
            background: #eff6ff;
            color: #2563eb;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .v-btn-filter-day:hover {
            background: #2563eb;
            color: #ffffff;
            border-color: #2563eb;
        }

        .v-hero-prod-grid {
                grid-template-columns: repeat(2, minmax(88px, 1fr));
            }
        }
        @media (max-width: 900px) {
            .v-hero-right-col {
                align-items: stretch !important;
                width: 100%;
            }
            /* Everyday Product Deliveries & Hero Filter Styles */
        .v-hero-prod-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            width: 100%;
            margin-bottom: 6px;
            gap: 8px;
            flex-wrap: wrap;
        }
        .v-hero-prod-header-title {
            font-size: 11px;
            font-weight: 700;
            color: #475569;
            display: flex;
            align-items: center;
            gap: 5px;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }
        .v-prod-date-badge {
            background: #eff6ff;
            color: #2563eb;
            border: 1px solid #bfdbfe;
            padding: 1px 6px;
            border-radius: 4px;
            font-size: 10.5px;
            font-weight: 700;
            text-transform: none;
        }
        .v-hero-prod-quick-filters {
            display: flex;
            align-items: center;
            gap: 4px;
            flex-wrap: wrap;
        }
        .v-prod-filter-btn {
            font-size: 11px;
            font-weight: 600;
            padding: 2px 7px;
            border-radius: 5px;
            border: 1px solid #cbd5e1;
            background: #ffffff;
            color: #475569;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .v-prod-filter-btn:hover {
            background: #f1f5f9;
            border-color: #94a3b8;
            color: #0f172a;
        }
        .v-prod-filter-btn.active {
            background: #2563eb;
            border-color: #2563eb;
            color: #ffffff;
            font-weight: 700;
        }
        .v-prod-day-picker {
            font-size: 11px;
            padding: 2px 5px;
            border-radius: 5px;
            border: 1px solid #cbd5e1;
            background: #ffffff;
            color: #334155;
            outline: none;
        }

        /* Everyday Daily Breakdown Card */
        .v-daily-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            margin-bottom: 1.5rem;
            box-shadow: 0 1px 3px rgba(0,0,0,0.03);
            overflow: hidden;
        }
        .v-daily-header {
            padding: 14px 18px;
            border-bottom: 1px solid #f1f5f9;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            background: #f8fafc;
        }
        .v-daily-title {
            font-size: 14.5px;
            font-weight: 800;
            color: #0f172a;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .v-daily-subtitle {
            font-size: 12px;
            color: #64748b;
            margin-top: 2px;
        }
        .v-daily-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 12.5px;
        }
        .v-daily-table th {
            background: #f8fafc;
            color: #475569;
            font-weight: 700;
            padding: 10px 14px;
            text-align: left;
            border-bottom: 1.5px solid #e2e8f0;
            white-space: nowrap;
        }
        .v-daily-table td {
            padding: 10px 14px;
            border-bottom: 1px solid #f1f5f9;
            color: #1e293b;
            vertical-align: middle;
        }
        .v-daily-table tr:hover {
            background: #f8fafc;
        }
        .v-prod-cases-badge {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            font-weight: 700;
            padding: 2px 7px;
            border-radius: 6px;
            font-size: 12px;
        }
        .v-btn-filter-day {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 11px;
            font-weight: 700;
            padding: 4px 10px;
            border-radius: 6px;
            border: 1px solid #bfdbfe;
            background: #eff6ff;
            color: #2563eb;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .v-btn-filter-day:hover {
            background: #2563eb;
            color: #ffffff;
            border-color: #2563eb;
        }

        .v-hero-prod-grid {
                grid-template-columns: repeat(4, 1fr);
                width: 100%;
            }
        }
        @media (max-width: 550px) {
            /* Everyday Product Deliveries & Hero Filter Styles */
        .v-hero-prod-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            width: 100%;
            margin-bottom: 6px;
            gap: 8px;
            flex-wrap: wrap;
        }
        .v-hero-prod-header-title {
            font-size: 11px;
            font-weight: 700;
            color: #475569;
            display: flex;
            align-items: center;
            gap: 5px;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }
        .v-prod-date-badge {
            background: #eff6ff;
            color: #2563eb;
            border: 1px solid #bfdbfe;
            padding: 1px 6px;
            border-radius: 4px;
            font-size: 10.5px;
            font-weight: 700;
            text-transform: none;
        }
        .v-hero-prod-quick-filters {
            display: flex;
            align-items: center;
            gap: 4px;
            flex-wrap: wrap;
        }
        .v-prod-filter-btn {
            font-size: 11px;
            font-weight: 600;
            padding: 2px 7px;
            border-radius: 5px;
            border: 1px solid #cbd5e1;
            background: #ffffff;
            color: #475569;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .v-prod-filter-btn:hover {
            background: #f1f5f9;
            border-color: #94a3b8;
            color: #0f172a;
        }
        .v-prod-filter-btn.active {
            background: #2563eb;
            border-color: #2563eb;
            color: #ffffff;
            font-weight: 700;
        }
        .v-prod-day-picker {
            font-size: 11px;
            padding: 2px 5px;
            border-radius: 5px;
            border: 1px solid #cbd5e1;
            background: #ffffff;
            color: #334155;
            outline: none;
        }

        /* Everyday Daily Breakdown Card */
        .v-daily-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            margin-bottom: 1.5rem;
            box-shadow: 0 1px 3px rgba(0,0,0,0.03);
            overflow: hidden;
        }
        .v-daily-header {
            padding: 14px 18px;
            border-bottom: 1px solid #f1f5f9;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            background: #f8fafc;
        }
        .v-daily-title {
            font-size: 14.5px;
            font-weight: 800;
            color: #0f172a;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .v-daily-subtitle {
            font-size: 12px;
            color: #64748b;
            margin-top: 2px;
        }
        .v-daily-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 12.5px;
        }
        .v-daily-table th {
            background: #f8fafc;
            color: #475569;
            font-weight: 700;
            padding: 10px 14px;
            text-align: left;
            border-bottom: 1.5px solid #e2e8f0;
            white-space: nowrap;
        }
        .v-daily-table td {
            padding: 10px 14px;
            border-bottom: 1px solid #f1f5f9;
            color: #1e293b;
            vertical-align: middle;
        }
        .v-daily-table tr:hover {
            background: #f8fafc;
        }
        .v-prod-cases-badge {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            font-weight: 700;
            padding: 2px 7px;
            border-radius: 6px;
            font-size: 12px;
        }
        .v-btn-filter-day {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 11px;
            font-weight: 700;
            padding: 4px 10px;
            border-radius: 6px;
            border: 1px solid #bfdbfe;
            background: #eff6ff;
            color: #2563eb;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .v-btn-filter-day:hover {
            background: #2563eb;
            color: #ffffff;
            border-color: #2563eb;
        }

        .v-hero-prod-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        /* Status Pills */
        .v-status-pill {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 700;
            text-transform: capitalize;
        }
        .v-pill-active { background: #dcfce7; color: #15803d; border: 1px solid #86efac; }
        .v-pill-loading { background: #fef3c7; color: #b45309; border: 1px solid #fde68a; }
        .v-pill-dispatched { background: #e0e7ff; color: #4338ca; border: 1px solid #c7d2fe; }
        .v-pill-inactive { background: #f1f5f9; color: #64748b; border: 1px solid #cbd5e1; }

        /* KPI Summary Grid */
        .v-kpi-grid {
            display: grid;
            grid-template-columns: repeat(5, 1fr);
            gap: 14px;
            margin-bottom: 1.5rem;
        }
        @media (max-width: 1200px) {
            .v-kpi-grid { grid-template-columns: repeat(3, 1fr); }
        }
        @media (max-width: 768px) {
            .v-kpi-grid { grid-template-columns: repeat(2, 1fr); }
        }
        @media (max-width: 480px) {
            .v-kpi-grid { grid-template-columns: 1fr; }
        }

        .v-kpi-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 1.15rem;
            box-shadow: 0 1px 3px rgba(0,0,0,0.02);
            position: relative;
            overflow: hidden;
            transition: transform 0.15s ease, box-shadow 0.15s ease;
        }
        .v-kpi-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(0,0,0,0.05);
        }
        .v-kpi-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 6px;
        }
        .v-kpi-lbl {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #64748b;
        }
        .v-kpi-icon {
            font-size: 18px;
            color: #94a3b8;
        }
        .v-kpi-val {
            font-size: 22px;
            font-weight: 800;
            color: #0f172a;
            line-height: 1.2;
        }
        .v-kpi-sub {
            font-size: 11px;
            color: #64748b;
            margin-top: 4px;
            font-weight: 600;
        }

        /* Specialized KPI Themes */
        .v-kpi-cash { border-color: #a7f3d0; background: #ecfdf5; }
        .v-kpi-cash .v-kpi-lbl { color: #065f46; }
        .v-kpi-cash .v-kpi-val { color: #047857; }
        .v-kpi-cash .v-kpi-sub { color: #059669; }
        .v-kpi-cash .v-kpi-icon { color: #10b981; }

        .v-kpi-credit, .v-kpi-upi { border-color: #bfdbfe; background: #eff6ff; }
        .v-kpi-credit .v-kpi-lbl, .v-kpi-upi .v-kpi-lbl { color: #1e40af; }
        .v-kpi-credit .v-kpi-val, .v-kpi-upi .v-kpi-val { color: #2563eb; }
        .v-kpi-credit .v-kpi-sub, .v-kpi-upi .v-kpi-sub { color: #3b82f6; }
        .v-kpi-credit .v-kpi-icon, .v-kpi-upi .v-kpi-icon { color: #2563eb; }

        .v-kpi-due { border-color: #fecaca; background: #fef2f2; }
        .v-kpi-due .v-kpi-lbl { color: #991b1b; }
        .v-kpi-due .v-kpi-val { color: #b91c1c; }
        .v-kpi-due .v-kpi-sub { color: #dc2626; }
        .v-kpi-due .v-kpi-icon { color: #ef4444; }

        .v-kpi-sales { border-color: #bfdbfe; background: #eff6ff; }
        .v-kpi-sales .v-kpi-lbl { color: #1e40af; }
        .v-kpi-sales .v-kpi-val { color: #2563eb; }
        .v-kpi-sales .v-kpi-sub { color: #3b82f6; }
        .v-kpi-sales .v-kpi-icon { color: #3b82f6; }

        /* Filter Toolbar Card */
        .v-filter-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 1.25rem 1.5rem;
            margin-bottom: 1.5rem;
            box-shadow: 0 1px 3px rgba(0,0,0,0.03);
        }
        .v-filter-form {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }
        .v-filter-row-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
        }
        .v-search-box {
            position: relative;
            flex: 1;
            min-width: 280px;
            max-width: 520px;
        }
        .v-search-box input {
            width: 100%;
            padding: 10px 38px 10px 38px;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            font-size: 13px;
            background: #f8fafc;
            color: #0f172a;
            box-sizing: border-box;
            outline: none;
            transition: all 0.15s ease;
        }
        .v-search-box input:focus {
            background: #ffffff;
            border-color: #2563eb;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
        }
        .v-search-box .search-icon {
            position: absolute;
            left: 12px;
            top: 50%;
            transform: translateY(-50%);
            color: #94a3b8;
            font-size: 18px;
            pointer-events: none;
        }
        .v-search-box .clear-icon {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            color: #94a3b8;
            font-size: 16px;
            cursor: pointer;
            text-decoration: none;
        }
        .v-search-box .clear-icon:hover { color: #ef4444; }

        /* Filter Presets Row */
        .v-preset-row {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
        }
        .v-preset-pill {
            font-size: 12px;
            font-weight: 600;
            padding: 6px 12px;
            border-radius: 20px;
            border: 1px solid #cbd5e1;
            background: #ffffff;
            color: #475569;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            transition: all 0.15s ease;
        }
        .v-preset-pill:hover {
            background: #f1f5f9;
            color: #0f172a;
            border-color: #94a3b8;
        }
        .v-preset-pill.active {
            background: #2563eb;
            color: #ffffff;
            border-color: #2563eb;
            font-weight: 700;
        }

        /* Custom Date Picker Inputs */
        .v-date-inputs {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .v-date-input-group {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 12px;
            font-weight: 600;
            color: #475569;
        }
        .v-date-input-group input[type="date"] {
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            padding: 6px 10px;
            font-size: 12px;
            color: #0f172a;
            background: #f8fafc;
            outline: none;
        }
        .v-date-input-group input[type="date"]:focus {
            border-color: #2563eb;
            background: #ffffff;
        }

        /* Active Filters Notification Bar */
        .v-active-filter-strip {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
            padding: 8px 12px;
            background: #f1f5f9;
            border-radius: 8px;
            font-size: 12px;
            color: #334155;
            margin-top: 4px;
        }
        .v-filter-tag {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            background: #ffffff;
            border: 1px solid #cbd5e1;
            padding: 2px 8px;
            border-radius: 4px;
            font-weight: 600;
        }

        /* Orders Table Section Card */
        .v-orders-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 1.5rem;
            margin-bottom: 1.5rem;
            box-shadow: 0 1px 3px rgba(0,0,0,0.03);
        }
        .v-orders-card-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 1rem;
            flex-wrap: wrap;
            gap: 10px;
        }
        .v-orders-card-title {
            font-size: 16px;
            font-weight: 800;
            color: #0f172a;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .v-count-badge {
            background: #2563eb;
            color: #ffffff;
            font-size: 12px;
            font-weight: 700;
            padding: 2px 8px;
            border-radius: 12px;
        }

        /* Data Table */
        .v-table-wrap {
            overflow-x: auto;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
        }
        .v-data-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 12px;
            text-align: left;
        }
        .v-data-table th {
            background: #f8fafc;
            color: #475569;
            font-weight: 700;
            text-transform: uppercase;
            font-size: 11px;
            letter-spacing: 0.04em;
            padding: 12px 14px;
            border-bottom: 1px solid #e2e8f0;
            white-space: nowrap;
        }
        .v-data-table td {
            padding: 12px 14px;
            border-bottom: 1px solid #f1f5f9;
            color: #1e293b;
            vertical-align: middle;
        }
        .v-data-table tr:hover td {
            background: #f8fafc;
        }
        .v-data-table tfoot td {
            background: #f8fafc;
            font-weight: 800;
            border-top: 2px solid #cbd5e1;
            border-bottom: none;
            color: #0f172a;
        }

        .bill-badge {
            display: inline-block;
            background: #eff6ff;
            color: #1d4ed8;
            border: 1px solid #bfdbfe;
            font-size: 10px;
            font-weight: 700;
            padding: 2px 6px;
            border-radius: 4px;
            margin-top: 3px;
        }
        .due-badge-alert {
            display: inline-block;
            color: #b91c1c;
            font-weight: 700;
            background: #fee2e2;
            padding: 2px 6px;
            border-radius: 4px;
            border: 1px solid #fca5a5;
        }

        /* Yard Load / Active Trip Card */
        .v-yard-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 1.5rem;
            margin-bottom: 1.5rem;
            box-shadow: 0 1px 3px rgba(0,0,0,0.03);
        }
        .v-chip {
            background: #f1f5f9;
            border: 1px solid #e2e8f0;
            color: #334155;
            font-size: 12px;
            font-weight: 600;
            padding: 4px 10px;
            border-radius: 6px;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        /* Modal Styles */
        .v-modal-overlay {
            display: none;
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(15, 23, 42, 0.6);
            backdrop-filter: blur(4px);
            z-index: 9999;
            align-items: center;
            justify-content: center;
            padding: 16px;
        }
        .v-modal-overlay.open { display: flex; }
        .v-modal-card {
            background: #ffffff;
            border-radius: 16px;
            max-width: 520px;
            width: 100%;
            padding: 24px;
            box-shadow: 0 20px 25px -5px rgba(0,0,0,0.2);
            position: relative;
            max-height: 90vh;
            overflow-y: auto;
        }
        .v-modal-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 16px;
            padding-bottom: 12px;
            border-bottom: 1px solid #e2e8f0;
        }
        .v-modal-title {
            font-size: 17px;
            font-weight: 800;
            color: #0f172a;
            margin: 0;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .v-modal-close {
            background: none;
            border: none;
            font-size: 24px;
            line-height: 1;
            color: #94a3b8;
            cursor: pointer;
            padding: 0;
        }
        .v-modal-close:hover { color: #dc2626; }
        .v-form-group {
            margin-bottom: 14px;
        }
        .v-form-group label {
            display: block;
            font-size: 12px;
            font-weight: 700;
            color: #334155;
            margin-bottom: 6px;
        }
        .v-form-group input, .v-form-group select, .v-form-group textarea {
            width: 100%;
            padding: 9px 12px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font-size: 13px;
            background: #f8fafc;
            color: #0f172a;
            box-sizing: border-box;
            outline: none;
        }
        .v-form-group input:focus, .v-form-group select:focus, .v-form-group textarea:focus {
            border-color: #2563eb;
            background: #ffffff;
        }
        .v-modal-actions {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 10px;
            margin-top: 20px;
            padding-top: 14px;
            border-top: 1px solid #f1f5f9;
        }
    </style>
</head>
<body>
    <div class="container">
        <!-- Main Sidebar -->
        <?php include __DIR__ . '/../includes/sidebar.php'; ?>

        <div class="main-content">
            <!-- Toast / Flash Messages -->
            <?php if (!empty($success_msg)): ?>
                <div style="background: #dcfce7; border: 1px solid #86efac; color: #15803d; padding: 12px 16px; border-radius: 10px; margin-bottom: 16px; display: flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600;">
                    <i class='bx bx-check-circle' style="font-size: 20px;"></i>
                    <?= htmlspecialchars($success_msg) ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($error_msg)): ?>
                <div style="background: #fee2e2; border: 1px solid #fca5a5; color: #b91c1c; padding: 12px 16px; border-radius: 10px; margin-bottom: 16px; display: flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600;">
                    <i class='bx bx-error-circle' style="font-size: 20px;"></i>
                    <?= htmlspecialchars($error_msg) ?>
                </div>
            <?php endif; ?>

            <!-- Header & Navigation Bar -->
            <div class="v-page-header">
                <div>
                    <div class="v-breadcrumb-nav">
                        <a href="../dashboard.php">Dashboard</a>
                        <i class='bx bx-chevron-right'></i>
                        <a href="index.php">Vehicless</a>
                        <i class='bx bx-chevron-right'></i>
                        <span><?= htmlspecialchars($vehicle['vehicle_number']) ?></span>
                    </div>
                    <div class="v-page-title-box">
                        <h1>
                            <i class='bx bxs-truck' style="color: #2563eb;"></i>
                            Vehicle Delivery Performance & Details
                        </h1>
                    </div>
                </div>
                <div class="v-header-btns">
                    <a href="index.php" class="btn-v-secondary" title="Return to fleet overview">
                        <i class='bx bx-left-arrow-alt'></i> Back
                    </a>
                 
                </div>
            </div>

            <!-- Vehicle Identity Hero Banner -->
            <div class="v-hero-card">
                <div>
                    <div class="v-plate-badge-lg">
                        <i class='bx bxs-truck'></i> <?= htmlspecialchars($vehicle['vehicle_number']) ?>
                    </div>
                          <div class="v-hero-info">
                    <div class="v-hero-title">
                        <span><?= htmlspecialchars($vehicle['vehicle_name'] ?: 'Delivery Vehicle') ?></span>
                        <?php
                            $st = strtolower($vehicle['status'] ?? 'active');
                            $statusClass = $st === 'loading' ? 'v-pill-loading' : ($st === 'dispatched' ? 'v-pill-dispatched' : ($st === 'inactive' ? 'v-pill-inactive' : 'v-pill-active'));
                        ?>
                        <!-- <span class="v-status-pill <?= $statusClass ?>">
                            <?= ucfirst($st) ?>
                        </span> -->
                    </div>
                    <div class="v-hero-meta">
                        <div class="v-hero-meta-item">
                            <i class='bx bx-user' style="color: #64748b; font-size: 16px;"></i>
                            <span>Driver: <strong><?= htmlspecialchars($vehicle['driver_name'] ?: 'Unassigned') ?></strong></span>
                        </div>
                        <?php if (!empty($vehicle['driver_phone'])): ?>
                            <div class="v-hero-meta-item">
                                <i class='bx bx-phone' style="color: #2563eb; font-size: 16px;"></i>
                                <a href="tel:<?= htmlspecialchars($vehicle['driver_phone']) ?>" style="color: #2563eb; text-decoration: none; font-weight: 700;">
                                    <?= htmlspecialchars($vehicle['driver_phone']) ?>
                                </a>
                                <?php if (!empty($whatsappPhone)): ?>
                                    <a href="https://wa.me/<?= $whatsappPhone ?>" target="_blank" style="color: #10b981; text-decoration: none; font-size: 16px; margin-left: 2px;" title="Chat on WhatsApp">
                                        <i class='bx bxl-whatsapp'></i>
                                    </a>
                                <?php endif; ?>
                            </div>
                        <?php else: ?>
                            <div class="v-hero-meta-item" style="color: #94a3b8;">
                                <i class='bx bx-phone-off'></i> No phone
                            </div>
                        <?php endif; ?>
                        <div class="v-hero-meta-item">
                            <i class='bx bx-map-pin' style="color: #ea580c; font-size: 16px;"></i>
                            <span>Zone: <strong><?= htmlspecialchars($vehicle['home_zone_name'] ?: 'All Central') ?></strong></span>
                        </div>
                       
                    </div>
                </div>
                </div>
          
                <div class="v-hero-right-col">
                    <!-- Daily Product Cases Header with Quick Day Switcher -->
                    <div class="v-hero-prod-header">
                        <div class="v-hero-prod-header-title">
                            <i class='bx bx-package' style="color: #2563eb; font-size: 15px;"></i>
                            <span>Cases Loaded / Delivered:</span>
                            <span class="v-prod-date-badge"><?= htmlspecialchars($currentDateLabel) ?></span>
                        </div>
                        <div class="v-hero-prod-quick-filters">
                            <a href="<?= buildViewFilterUrl(['date' => 'today', 'from_date' => '', 'to_date' => '']) ?>" 
                               class="v-prod-filter-btn <?= $filterDate === 'today' ? 'active' : '' ?>" title="View today's cases">
                                Today
                            </a>
                            <a href="<?= buildViewFilterUrl(['date' => 'yesterday', 'from_date' => '', 'to_date' => '']) ?>" 
                               class="v-prod-filter-btn <?= $filterDate === 'yesterday' ? 'active' : '' ?>" title="View yesterday's cases">
                                Yesterday
                            </a>
                            <a href="<?= buildViewFilterUrl(['date' => 'all', 'from_date' => '', 'to_date' => '']) ?>" 
                               class="v-prod-filter-btn <?= $filterDate === 'all' ? 'active' : '' ?>" title="View all-time cases">
                                All Time
                            </a>
                            <input type="date" 
                                   class="v-prod-day-picker"
                                   value="<?= ($filterDate === 'custom' && $fromDate === $toDate && !empty($fromDate)) ? htmlspecialchars($fromDate) : '' ?>" 
                                   onchange="if(this.value) window.location.href='view.php?id=<?= $vehicleId ?>&date=custom&from_date=' + this.value + '&to_date=' + this.value;" 
                                   title="Filter to any specific date">
                        </div>
                    </div>

                    <!-- Four Product Loaded / Delivered & Left Cases Boxes -->
                    <div class="v-hero-prod-grid">
                        <?php 
                        $prodThemes = [
                            0 => ['bg' => '#f0f9ff', 'border' => '#bae6fd', 'color' => '#0284c7', 'icon' => 'bx-droplet'],
                            1 => ['bg' => '#eff6ff', 'border' => '#bfdbfe', 'color' => '#2563eb', 'icon' => 'bx-water'],
                            2 => ['bg' => '#f5f3ff', 'border' => '#ddd6fe', 'color' => '#7c3aed', 'icon' => 'bxs-drink'],
                            3 => ['bg' => '#ecfdf5', 'border' => '#a7f3d0', 'color' => '#059669', 'icon' => 'bx-package'],
                        ];
                        foreach ($vProductsList as $idx => $pItem): 
                            $theme = $prodThemes[$idx % 4];
                        ?>
                            <div class="v-prod-metric-box" style="background: <?= $theme['bg'] ?>; border-color: <?= $theme['border'] ?>;" title="<?= htmlspecialchars($pItem['name']) ?>: <?= number_format($pItem['loaded_cases']) ?> cs loaded, <?= number_format($pItem['total_cases']) ?> cs delivered, <?= number_format($pItem['left_cases']) ?> cs left in '<?= htmlspecialchars($currentDateLabel) ?>' (Lifetime: <?= number_format($pItem['lifetime_loaded_cases']) ?> loaded / <?= number_format($pItem['lifetime_cases']) ?> delivered)">
                                <div class="v-prod-metric-title" style="color: <?= $theme['color'] ?>;">
                                    <i class='bx <?= $theme['icon'] ?>'></i>
                                    <span><?= htmlspecialchars($pItem['name']) ?></span>
                                </div>
                                <div class="v-prod-metric-pair">
                                    <div class="v-prod-stat-item">
                                        <span class="v-prod-stat-val"><?= number_format($pItem['loaded_cases']) ?></span>
                                        <span class="v-prod-stat-lbl">Loaded</span>
                                    </div>
                                    <span class="v-prod-stat-sep">/</span>
                                    <div class="v-prod-stat-item">
                                        <span class="v-prod-stat-val" style="color: <?= $theme['color'] ?>;"><?= number_format($pItem['total_cases']) ?></span>
                                        <span class="v-prod-stat-lbl">Delivered</span>
                                    </div>
                                </div>
                                <div class="v-prod-metric-sub">
                                    Left: <strong style="color: <?= $pItem['left_cases'] > 0 ? '#d97706' : '#059669' ?>;"><?= number_format($pItem['left_cases']) ?> cs</strong> <?= ($filterDate === 'all' ? '(All Time)' : '(' . htmlspecialchars($currentDateLabel) . ')') ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <?php if ($activeLoadedCases > 0): ?>
                        <form method="POST" onsubmit="return confirm('Clear active yard trip load for this vehicle? Lifetime deliveries and past receipts are preserved.');" style="margin: 0;">
                            <input type="hidden" name="action" value="reset_load">
                            <input type="hidden" name="vehicle_id" value="<?= $vehicleId ?>">
                            <button type="submit" class="btn-v-danger" style="padding: 4px 8px; font-size: 11px;" title="Reset active trip load">
                                <i class='bx bx-reset'></i> Clear Trip Load
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>

            <!-- KPI Summary Cards Grid (Authoritative for selected date range) -->
            <div class="v-kpi-grid">
                <!-- 1. Orders Delivered -->
                <div class="v-kpi-card">
                    <div class="v-kpi-header">
                        <span class="v-kpi-lbl">Orders Delivered</span>
                        <i class='bx bx-check-double v-kpi-icon'></i>
                    </div>
                    <div class="v-kpi-val"><?= number_format($summary['total_orders']) ?></div>
                    <div class="v-kpi-sub"><?= number_format($summary['total_cases']) ?> cases completed</div>
                </div>

                <!-- 2. Cash Collected -->
                <div class="v-kpi-card v-kpi-cash">
                    <div class="v-kpi-header">
                        <span class="v-kpi-lbl">Cash Collected</span>
                        <i class='bx bx-money v-kpi-icon'></i>
                    </div>
                    <div class="v-kpi-val"><?= $summary['formatted_cash'] ?></div>
                    <div class="v-kpi-sub">Cash Received</div>
                </div>

                <!-- 3. UPI / Online Amount -->
                <div class="v-kpi-card v-kpi-upi">
                    <div class="v-kpi-header">
                        <span class="v-kpi-lbl">UPI / Online</span>
                        <i class='bx bx-mobile-alt v-kpi-icon'></i>
                    </div>
                    <div class="v-kpi-val"><?= $summary['formatted_credit'] ?></div>
                    <div class="v-kpi-sub">GPay, PhonePe, Cards</div>
                </div>

                <!-- 4. Credit / Pending Due -->
                <div class="v-kpi-card v-kpi-due">
                    <div class="v-kpi-header">
                        <span class="v-kpi-lbl">Credit / Pending Due</span>
                        <i class='bx bx-error-circle v-kpi-icon'></i>
                    </div>
                    <div class="v-kpi-val"><?= $summary['formatted_due'] ?></div>
                    <div class="v-kpi-sub">Pending Ledger Balance</div>
                </div>

                <!-- 5. Total Order Value -->
                <div class="v-kpi-card v-kpi-sales">
                    <div class="v-kpi-header">
                        <span class="v-kpi-lbl">Total Delivered Value</span>
                        <i class='bx bx-receipt v-kpi-icon'></i>
                    </div>
                    <div class="v-kpi-val"><?= $summary['formatted_sales'] ?></div>
                    <div class="v-kpi-sub">Total</div>
                </div>
            </div>

            <!-- Comprehensive Filter Toolbar (Shop Name / Phone Search + Daily/Monthly/Custom Date) -->
            <div class="v-filter-card">
                <form method="GET" action="view.php" class="v-filter-form">
                    <input type="hidden" name="id" value="<?= $vehicleId ?>">

                    <div class="v-filter-row-top">
                        <!-- Search Box for Shop Name or Phone Number -->
                        <div class="v-search-box">
                            <i class='bx bx-search search-icon'></i>
                            <input type="text" name="search" value="<?= htmlspecialchars($searchQuery) ?>" placeholder="Search shop name, phone number, customer, or bill #..." autocomplete="off">
                            <?php if (!empty($searchQuery)): ?>
                                <a href="<?= buildViewFilterUrl(['search' => '']) ?>" class="clear-icon" title="Clear search">&times;</a>
                            <?php endif; ?>
                        </div>

                        <!-- Date Preset Buttons -->
                        <div class="v-preset-row">
                            <a href="<?= buildViewFilterUrl(['date' => 'all']) ?>" class="v-preset-pill <?= $filterDate === 'all' ? 'active' : '' ?>">
                                All Time
                            </a>
                            <a href="<?= buildViewFilterUrl(['date' => 'today']) ?>" class="v-preset-pill <?= $filterDate === 'today' ? 'active' : '' ?>">
                                <i class='bx bx-sun'></i> Today
                            </a>
                            <a href="<?= buildViewFilterUrl(['date' => 'yesterday']) ?>" class="v-preset-pill <?= $filterDate === 'yesterday' ? 'active' : '' ?>">
                                Yesterday
                            </a>
                            <a href="<?= buildViewFilterUrl(['date' => 'this_week']) ?>" class="v-preset-pill <?= in_array($filterDate, ['weekly', 'this_week']) ? 'active' : '' ?>">
                                This Week
                            </a>
                            <a href="<?= buildViewFilterUrl(['date' => 'this_month']) ?>" class="v-preset-pill <?= in_array($filterDate, ['monthly', 'this_month']) ? 'active' : '' ?>">
                                <i class='bx bx-calendar'></i> This Month
                            </a>
                        </div>
                    </div>

                    <!-- Custom Date Range & Action Buttons -->
                    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; padding-top: 6px; border-top: 1px dashed #e2e8f0;">
                        <div class="v-date-inputs">
                            <span style="font-size: 12px; font-weight: 700; color: #475569; display: flex; align-items: center; gap: 4px;">
                                <i class='bx bx-calendar-event' style="font-size: 16px; color: #2563eb;"></i> Custom Date Range:
                            </span>
                            <div class="v-date-input-group">
                                <span>From:</span>
                                <input type="date" name="from_date" value="<?= htmlspecialchars($fromDate) ?>">
                            </div>
                            <div class="v-date-input-group">
                                <span>To:</span>
                                <input type="date" name="to_date" value="<?= htmlspecialchars($toDate) ?>">
                            </div>
                        </div>

                        <div style="display: flex; align-items: center; gap: 8px;">
                            <button type="submit" class="btn-v-primary">
                                <i class='bx bx-filter-alt'></i> Apply Filters
                            </button>
                            <?php if ($filterDate !== 'all' || !empty($searchQuery) || !empty($fromDate) || !empty($toDate)): ?>
                                <a href="view.php?id=<?= $vehicleId ?>" class="btn-v-secondary" title="Reset all search & date filters">
                                    <i class='bx bx-reset'></i> Reset
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Active Filters Notification Strip -->
                    <?php if ($filterDate !== 'all' || !empty($searchQuery)): ?>
                        <div class="v-active-filter-strip">
                            <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                                <span style="font-weight: 700; color: #0f172a;">Active Filters:</span>
                                <?php if (!empty($searchQuery)): ?>
                                    <span class="v-filter-tag">
                                        <i class='bx bx-search'></i> Search: "<strong><?= htmlspecialchars($searchQuery) ?></strong>"
                                        <a href="<?= buildViewFilterUrl(['search' => '']) ?>" style="color: #ef4444; text-decoration: none; font-weight: 800; margin-left: 2px;">&times;</a>
                                    </span>
                                <?php endif; ?>
                                <?php if ($filterDate !== 'all'): ?>
                                    <span class="v-filter-tag">
                                        <i class='bx bx-calendar'></i> Period: "<strong><?= htmlspecialchars($currentDateLabel) ?></strong>"
                                        <a href="<?= buildViewFilterUrl(['date' => 'all']) ?>" style="color: #ef4444; text-decoration: none; font-weight: 800; margin-left: 2px;">&times;</a>
                                    </span>
                                <?php endif; ?>
                            </div>
                            <div style="font-weight: 700; color: #2563eb;">
                                <?= count($orders) ?> matching order<?= count($orders) === 1 ? '' : 's' ?> found
                            </div>
                        </div>
                    <?php endif; ?>
                </form>
            </div>

            <!-- Everyday Daily Product Loads & Deliveries Breakdown -->
            <div id="daily-breakdown" class="v-daily-card">
                <div class="v-daily-header">
                    <div>
                        <div class="v-daily-title">
                            <i class='bx bx-calendar-check' style="color: #2563eb; font-size: 20px;"></i>
                            <span>Everyday Product Loads & Deliveries Breakdown</span>
                            <span class="v-count-badge"><?= count($vDailyProductBreakdown) ?> active days</span>
                        </div>
                        <div class="v-daily-subtitle">
                            Daily breakdown of cases loaded, delivered, and left by <?= htmlspecialchars($vehicle['vehicle_number']) ?>
                        </div>
                    </div>
                    <?php if ($filterDate !== 'all'): ?>
                        <div>
                            <a href="<?= buildViewFilterUrl(['date' => 'all', 'from_date' => '', 'to_date' => '']) ?>" class="btn-v-secondary" style="padding: 5px 10px; font-size: 11.5px;">
                                <i class='bx bx-show'></i> Show All Days
                            </a>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="v-table-wrap">
                    <table class="v-daily-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th style="text-align: center;">Orders</th>
                                <?php foreach ($vProductsList as $pHead): ?>
                                    <th style="text-align: center;"><?= htmlspecialchars($pHead['name']) ?> (L / D)</th>
                                <?php endforeach; ?>
                                <th style="text-align: right;">Day Total (L / D / Left)</th>
                                <th style="text-align: right;">Delivered Sales</th>
                                <th style="text-align: center;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($vDailyProductBreakdown)): ?>
                                <tr>
                                    <td colspan="<?= 5 + count($vProductsList) ?>" style="text-align: center; padding: 32px 16px; color: #64748b;">
                                        <i class='bx bx-calendar-x' style="font-size: 32px; color: #cbd5e1; display: block; margin-bottom: 6px;"></i>
                                        No daily product loads or deliveries recorded yet for this vehicle.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php 
                                $isTodayDate = date('Y-m-d');
                                $isYestDate = date('Y-m-d', strtotime('-1 day'));
                                foreach ($vDailyProductBreakdown as $dDate => $dRow): 
                                    $isRowFiltered = ($filterDate === 'custom' && $fromDate === $dDate && $toDate === $dDate)
                                        || ($filterDate === 'today' && $dDate === $isTodayDate)
                                        || ($filterDate === 'yesterday' && $dDate === $isYestDate);
                                ?>
                                    <tr style="<?= $isRowFiltered ? 'background: #eff6ff;' : '' ?>">
                                        <td style="font-weight: 700; color: #0f172a;">
                                            <div style="display: flex; align-items: center; gap: 6px;">
                                                <i class='bx bx-calendar' style="color: #64748b;"></i>
                                                <span><?= date('d M Y, l', strtotime($dDate)) ?></span>
                                                <?php if ($dDate === $isTodayDate): ?>
                                                    <span style="font-size: 10px; background: #dcfce7; color: #166534; padding: 1px 6px; border-radius: 9999px; font-weight: 800;">Today</span>
                                                <?php elseif ($dDate === $isYestDate): ?>
                                                    <span style="font-size: 10px; background: #f1f5f9; color: #475569; padding: 1px 6px; border-radius: 9999px; font-weight: 800;">Yesterday</span>
                                                <?php endif; ?>
                                                <?php if ($isRowFiltered): ?>
                                                    <span style="font-size: 10px; background: #2563eb; color: #ffffff; padding: 1px 6px; border-radius: 9999px; font-weight: 800;">Active Filter</span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td style="text-align: center; font-weight: 600; color: #475569;">
                                            <?= $dRow['orders'] ?> order<?= $dRow['orders'] === 1 ? '' : 's' ?>
                                        </td>
                                        <?php foreach ($vProductsList as $pCol): 
                                            $pId = (int)$pCol['product_id'];
                                            $pLoaded = (int)($dRow['loaded_products'][$pId] ?? 0);
                                            $pCases = (int)($dRow['products'][$pId] ?? 0);
                                            $pLeft = (int)($dRow['left_products'][$pId] ?? max(0, $pLoaded - $pCases));
                                        ?>
                                            <td style="text-align: center;">
                                                <?php if ($pLoaded > 0 || $pCases > 0): ?>
                                                    <div class="v-daily-cell-stack" title="Loaded: <?= number_format($pLoaded) ?> cs | Delivered: <?= number_format($pCases) ?> cs | Left: <?= number_format($pLeft) ?> cs">
                                                        <span class="v-prod-cases-badge" style="background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe;">
                                                            <strong style="color: #0f172a;"><?= number_format($pLoaded) ?></strong>
                                                            <span style="color: #94a3b8; font-weight: 600;">/</span>
                                                            <strong><?= number_format($pCases) ?></strong> cs
                                                        </span>
                                                        <span class="v-daily-left-pill <?= $pLeft === 0 ? 'zero' : '' ?>">
                                                            Left: <?= number_format($pLeft) ?>
                                                        </span>
                                                    </div>
                                                <?php else: ?>
                                                    <span style="color: #cbd5e1; font-weight: 500;">-</span>
                                                <?php endif; ?>
                                            </td>
                                        <?php endforeach; ?>
                                        <td style="text-align: right; font-weight: 800; color: #0f172a; font-size: 13px;">
                                            <div style="display: inline-flex; flex-direction: column; align-items: flex-end; gap: 3px;">
                                                <span style="background: #ecfdf5; color: #047857; padding: 3px 8px; border-radius: 6px; border: 1px solid #a7f3d0; white-space: nowrap;">
                                                    <span style="color: #0f172a;"><?= number_format($dRow['total_loaded']) ?></span> / <?= number_format($dRow['total_cases']) ?> cs
                                                </span>
                                                <span class="v-daily-left-pill <?= $dRow['total_left'] === 0 ? 'zero' : '' ?>">
                                                    Left: <?= number_format($dRow['total_left']) ?> cs
                                                </span>
                                            </div>
                                        </td>
                                        <td style="text-align: right; font-weight: 700; color: #0f172a;">
                                            ₹<?= number_format($dRow['sales'], 2) ?>
                                        </td>
                                        <td style="text-align: center;">
                                            <?php if ($isRowFiltered): ?>
                                                <a href="<?= buildViewFilterUrl(['date' => 'all', 'from_date' => '', 'to_date' => '']) ?>" 
                                                   class="btn-v-secondary" style="padding: 3px 8px; font-size: 11px;" title="Clear date filter">
                                                    <i class='bx bx-x'></i> Clear
                                                </a>
                                            <?php else: ?>
                                                <a href="<?= buildViewFilterUrl(['date' => 'custom', 'from_date' => $dDate, 'to_date' => $dDate]) ?>" 
                                                   class="v-btn-filter-day" title="Filter entire page to this specific day">
                                                    <i class='bx bx-filter'></i> Filter Day
                                                </a>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Delivered Orders Data Table -->
            <div class="v-orders-card">
                <div class="v-orders-card-header">
                    <div class="v-orders-card-title">
                        <i class='bx bx-list-check' style="color: #2563eb; font-size: 20px;"></i>
                        <span>Delivered Orders from <?= htmlspecialchars($vehicle['vehicle_number']) ?></span>
                        <span class="v-count-badge"><?= count($orders) ?> orders</span>
                    </div>
                    <div style="font-size: 13px; font-weight: 700; color: #475569;">
                        Total Value: <strong style="color: #0f172a; font-size: 15px;"><?= $summary['formatted_sales'] ?></strong>
                    </div>
                </div>

                <div class="v-table-wrap">
                    <table class="v-data-table">
                        <thead>
                            <tr>
                                <th># Order / Bill</th>
                                <th>Delivered Date & Time</th>
                                <th>Shop & Customer</th>
                                <th>Phone</th>
                                <th>Location / Zone</th>
                                <th>Items & Cases</th>
                                <th style="text-align: right;">Total Amount</th>
                                <th style="text-align: right;">Cash Paid</th>
                                <th style="text-align: right;">UPI (Online)</th>
                                <th style="text-align: right;">Credit (Due Balance)</th>
                                <th style="text-align: center;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($orders)): ?>
                                <tr>
                                    <td colspan="11" style="text-align: center; padding: 48px 16px; color: #64748b;">
                                        <i class='bx bx-package' style="font-size: 42px; color: #cbd5e1; display: block; margin-bottom: 8px;"></i>
                                        <strong style="color: #0f172a; font-size: 15px;">No Delivered Orders Found</strong>
                                        <div style="font-size: 13px; margin-top: 4px; max-width: 480px; margin-left: auto; margin-right: auto;">
                                            No completed deliveries match your filter criteria for 
                                            <strong><?= htmlspecialchars($vehicle['vehicle_number']) ?></strong> in period 
                                            "<strong><?= htmlspecialchars($currentDateLabel) ?></strong>"
                                            <?php if (!empty($searchQuery)): ?>
                                                matching search "<strong><?= htmlspecialchars($searchQuery) ?></strong>"
                                            <?php endif; ?>.
                                        </div>
                                        <?php if ($filterDate !== 'all' || !empty($searchQuery)): ?>
                                            <div style="margin-top: 14px;">
                                                <a href="view.php?id=<?= $vehicleId ?>" class="btn-v-secondary">
                                                    <i class='bx bx-reset'></i> Clear All Filters
                                                </a>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($orders as $ord): ?>
                                    <?php
                                        $dueVal = (float)$ord['due_amount'];
                                        $ordPhone = preg_replace('/[^0-9]/', '', $ord['phone'] ?? '');
                                        $ordWaPhone = strlen($ordPhone) === 10 ? ('91' . $ordPhone) : $ordPhone;
                                    ?>
                                    <tr>
                                        <!-- Order # & Bill Badge -->
                                        <td>
                                            <a href="../orders/view.php?id=<?= urlencode($ord['order_id']) ?>" target="_blank" style="color: #2563eb; font-weight: 700; text-decoration: none;" title="Open order #<?= htmlspecialchars($ord['order_number'] ?: $ord['order_id']) ?>">
                                                #<?= htmlspecialchars($ord['order_number'] ?: $ord['order_id']) ?>
                                            </a>
                                            <?php if (!empty($ord['bill_number'])): ?>
                                                <div>
                                                    <span class="bill-badge">Bill #<?= htmlspecialchars($ord['bill_number']) ?></span>
                                                </div>
                                            <?php endif; ?>
                                        </td>

                                        <!-- Delivered Date -->
                                        <td style="white-space: nowrap; color: #475569;">
                                            <i class='bx bx-time-five' style="color: #94a3b8;"></i>
                                            <?= htmlspecialchars($ord['formatted_date']) ?>
                                        </td>

                                        <!-- Shop & Customer -->
                                        <td>
                                            <div style="font-weight: 700; color: #0f172a; font-size: 13px;">
                                                <?= htmlspecialchars($ord['shop_name'] ?: ($ord['customer_name'] ?: 'Retail Shop')) ?>
                                            </div>
                                            <?php if (!empty($ord['shop_name']) && !empty($ord['customer_name'])): ?>
                                                <div style="font-size: 11px; color: #64748b;">
                                                    Attn: <?= htmlspecialchars($ord['customer_name']) ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>

                                        <!-- Phone -->
                                        <td style="white-space: nowrap;">
                                            <?php if (!empty($ord['phone'])): ?>
                                                <a href="tel:<?= htmlspecialchars($ord['phone']) ?>" style="color: #2563eb; font-weight: 600; text-decoration: none;" title="Call customer">
                                                    <i class='bx bx-phone'></i> <?= htmlspecialchars($ord['phone']) ?>
                                                </a>
                                                <?php if (!empty($ordWaPhone)): ?>
                                                    <a href="https://wa.me/<?= $ordWaPhone ?>" target="_blank" style="color: #10b981; font-size: 15px; margin-left: 4px;" title="Chat on WhatsApp">
                                                        <i class='bx bxl-whatsapp'></i>
                                                    </a>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <span style="color: #94a3b8; font-size: 11px;">-</span>
                                            <?php endif; ?>
                                        </td>

                                        <!-- Location / Zone -->
                                        <td>
                                            <div style="color: #334155; font-weight: 500;">
                                                <?= htmlspecialchars($ord['location'] ?: ($ord['address'] ?: '-')) ?>
                                            </div>
                                            <?php if (!empty($ord['zone_name'])): ?>
                                                <span style="font-size: 10px; background: #f1f5f9; color: #475569; padding: 2px 6px; border-radius: 4px; border: 1px solid #e2e8f0; display: inline-block; margin-top: 2px;">
                                                    <i class='bx bx-map-pin'></i> <?= htmlspecialchars($ord['zone_name']) ?>
                                                </span>
                                            <?php endif; ?>
                                        </td>

                                        <!-- Items & Cases Breakdown -->
                                        <td>
                                            <div style="color: #1e40af; font-weight: 600;">
                                                <?= htmlspecialchars($ord['items_detail'] ?: ($ord['total_cases'] . ' cs')) ?>
                                            </div>
                                            <div style="font-size: 11px; color: #64748b;">
                                                <strong><?= (int)$ord['total_cases'] ?> cs</strong> total
                                            </div>
                                        </td>

                                        <!-- Total Amount -->
                                        <td style="text-align: right; font-weight: 800; color: #0f172a; font-size: 13px;">
                                            <?= $ord['formatted_total'] ?>
                                        </td>

                                        <!-- Cash -->
                                        <td style="text-align: right; font-weight: 700; color: #047857;">
                                            <?= $ord['formatted_cash'] ?>
                                        </td>

                                        <!-- UPI (Online) -->
                                        <td style="text-align: right; font-weight: 700; color: #2563eb;">
                                            <?= $ord['formatted_credit'] ?>
                                        </td>

                                        <!-- Credit (Due Balance) -->
                                        <td style="text-align: right;">
                                            <?php if ($dueVal > 0): ?>
                                                <span class="due-badge-alert" title="Pending Credit Due Balance">
                                                    <?= $ord['formatted_due'] ?>
                                                </span>
                                            <?php else: ?>
                                                <span style="color: #64748b;">₹0.00</span>
                                            <?php endif; ?>
                                        </td>

                                        <!-- Action -->
                                        <td style="text-align: center; white-space: nowrap;">
                                            <a href="../orders/view.php?id=<?= urlencode($ord['order_id']) ?>" target="_blank" class="btn-v-secondary" style="padding: 4px 10px; font-size: 11px;" title="View Order #<?= htmlspecialchars($ord['order_number'] ?: $ord['order_id']) ?>">
                                                <i class='bx bx-show'></i> View
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                        <?php if (!empty($orders)): ?>
                            <tfoot>
                                <tr>
                                    <td colspan="5" style="text-align: right; padding-right: 14px;">
                                        Total for Selected Orders (<?= count($orders) ?> orders):
                                    </td>
                                    <td>
                                        <strong><?= number_format($summary['total_cases']) ?> cs</strong>
                                    </td>
                                    <td style="text-align: right;">
                                        <?= $summary['formatted_sales'] ?>
                                    </td>
                                    <td style="text-align: right; color: #047857;">
                                        <?= $summary['formatted_cash'] ?>
                                    </td>
                                    <td style="text-align: right; color: #2563eb;">
                                        <?= $summary['formatted_credit'] ?>
                                    </td>
                                    <td style="text-align: right; color: #b91c1c;">
                                        <?= $summary['formatted_due'] ?>
                                    </td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
            </div>

            <!-- Yard Trip Load & Zone Breakdown Card -->
            <div class="v-yard-card">
                <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 1rem; flex-wrap: wrap; gap: 10px;">
                    <h3 style="margin: 0; font-size: 15px; font-weight: 800; color: #0f172a; display: flex; align-items: center; gap: 8px;">
                        <i class='bx bx-map-alt' style="color: #2563eb;"></i>
                        Active Trip Yard Load: <?= $activeLoadedCases ?> cases loaded
                    </h3>
                    <button type="button" class="btn-v-primary" onclick="openLoadCasesModal()" style="font-size: 12px; padding: 6px 12px;">
                        <i class='bx bx-plus'></i> Load More Cases
                    </button>
                </div>

                <div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
                    <?php if (!empty($activeZoneBreakdown)): ?>
                        <?php foreach ($activeZoneBreakdown as $zb): ?>
                            <span class="v-chip">
                                <i class='bx bx-map-pin' style="color: #2563eb;"></i>
                                <?= htmlspecialchars($zb['zone_name'] ?: 'Zone #' . $zb['zone_id']) ?>: 
                                <strong style="color: #0f172a; margin-left: 2px;"><?= (int)$zb['cases'] ?> cs</strong>
                            </span>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div style="font-size: 12px; color: #94a3b8; font-style: italic;">
                            Vehicle currently has no active yard trip cases loaded.
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal: Load Cases -->
    <div id="modalLoadCases" class="v-modal-overlay">
        <div class="v-modal-card">
            <div class="v-modal-header">
                <h3 class="v-modal-title">
                    <i class='bx bx-package' style="color: #2563eb;"></i>
                    Load Cases: <?= htmlspecialchars($vehicle['vehicle_number']) ?>
                </h3>
                <button type="button" class="v-modal-close" onclick="closeLoadCasesModal()">&times;</button>
            </div>
            <form method="POST" action="view.php?<?= http_build_query($_GET) ?>">
                <input type="hidden" name="action" value="load_cases">
                <input type="hidden" name="vehicle_id" value="<?= $vehicleId ?>">

                <div class="v-form-group">
                    <label>Destination Zone (Optional):</label>
                    <select name="zone_id">
                        <option value="">-- General / Multi-Zone Load --</option>
                        <?php foreach ($zonesList as $z): ?>
                            <option value="<?= $z['id'] ?>" <?= ($vehicle['zone_id'] == $z['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($z['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="v-form-group">
                    <label>Target Shop Name (Optional):</label>
                    <input type="text" name="shop_name" list="shopsList" placeholder="e.g. Al Madeena Supermarket" autocomplete="off">
                    <datalist id="shopsList">
                        <?php foreach ($allShopsList as $s): ?>
                            <option value="<?= htmlspecialchars($s['shop_name']) ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                </div>

                <div class="v-form-group">
                    <label>Number of Cases to Load: <span style="color: #dc2626;">*</span></label>
                    <input type="text" id="loadCasesInput" name="cases" min="1" max="1000" placeholder="e.g. 50" required>
                </div>

                <div class="v-form-group">
                    <label>Trip / Loading Notes (Optional):</label>
                    <input type="text" name="notes" placeholder="e.g. Morning run, Batch A">
                </div>

                <div class="v-modal-actions">
                    <button type="button" class="btn-v-secondary" onclick="closeLoadCasesModal()">Cancel</button>
                    <button type="submit" class="btn-v-primary">Confirm & Load</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal: Edit Vehicle Details -->
    <div id="modalEditVehicle" class="v-modal-overlay">
        <div class="v-modal-card">
            <div class="v-modal-header">
                <h3 class="v-modal-title">
                    <i class='bx bx-edit' style="color: #2563eb;"></i>
                    Edit Vehicle Profile
                </h3>
                <button type="button" class="v-modal-close" onclick="closeEditVehicleModal()">&times;</button>
            </div>
            <form method="POST" action="view.php?<?= http_build_query($_GET) ?>">
                <input type="hidden" name="action" value="edit_vehicle">
                <input type="hidden" name="vehicle_id" value="<?= $vehicleId ?>">

                <div class="v-form-group">
                    <label>Vehicle Plate Number: <span style="color: #dc2626;">*</span></label>
                    <input type="text" name="vehicle_number" value="<?= htmlspecialchars($vehicle['vehicle_number']) ?>" required>
                </div>

                <div class="v-form-group">
                    <label>Model / Vehicle Name:</label>
                    <input type="text" name="vehicle_name" value="<?= htmlspecialchars($vehicle['vehicle_name']) ?>" placeholder="e.g. Tata Ace Gold">
                </div>

                <div class="v-form-group">
                    <label>Driver Full Name:</label>
                    <input type="text" name="driver_name" value="<?= htmlspecialchars($vehicle['driver_name']) ?>">
                </div>

                <div class="v-form-group">
                    <label>Driver Phone Number:</label>
                    <input type="text" name="driver_phone" value="<?= htmlspecialchars($vehicle['driver_phone']) ?>" placeholder="10-digit mobile number">
                </div>

                <div class="v-form-group">
                    <label>Base Zone:</label>
                    <select name="zone_id">
                        <option value="">-- Unassigned Base Zone --</option>
                        <?php foreach ($zonesList as $z): ?>
                            <option value="<?= $z['id'] ?>" <?= ($vehicle['zone_id'] == $z['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($z['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="v-form-group">
                    <label>Capacity (in Cases):</label>
                    <input type="text" name="capacity_cases" value="<?= (int)($vehicle['capacity_cases'] ?? 100) ?>" min="1" max="5000">
                </div>

                <div class="v-modal-actions">
                    <button type="button" class="btn-v-secondary" onclick="closeEditVehicleModal()">Cancel</button>
                    <button type="submit" class="btn-v-primary">Save Changes</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Scripts -->
    <script>
        function openLoadCasesModal() {
            const m = document.getElementById('modalLoadCases');
            const inpt = document.getElementById('loadCasesInput');
            if (m) m.classList.add('open');
            if (inpt) setTimeout(() => inpt.focus(), 100);
        }
        function closeLoadCasesModal() {
            const m = document.getElementById('modalLoadCases');
            if (m) m.classList.remove('open');
        }

        function openEditVehicleModal() {
            const m = document.getElementById('modalEditVehicle');
            if (m) m.classList.add('open');
        }
        function closeEditVehicleModal() {
            const m = document.getElementById('modalEditVehicle');
            if (m) m.classList.remove('open');
        }

        // Close on Escape key
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                closeLoadCasesModal();
                closeEditVehicleModal();
            }
        });
    </script>
</body>
</html>

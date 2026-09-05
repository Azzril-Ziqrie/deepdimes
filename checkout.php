<?php
session_start();

// Tangkap pilihan currency dari URL (sama seperti index.php / product.php)
if (isset($_GET['currency']) && in_array(strtoupper($_GET['currency']), ['IDR', 'USD'])) {
    $_SESSION['currency'] = strtoupper($_GET['currency']);
}

require_once __DIR__ . '/config/database.php';

/* ── brand constants ─────────────────────────────────── */
$brandName = 'PASTPRESENTFURTHER';
$brandLogo = '11newlogo.PNG';

// Default ke IDR jika belum ada session
$currentCurrency = $_SESSION['currency'] ?? 'IDR';

/* ── helpers ─────────────────────────────────────────── */
function moneyFormatCheckout(float $amount, string $currency): string
{
    if ($currency === 'USD') {
        return '$' . number_format($amount, 2, '.', ',');
    }
    return 'RP ' . number_format($amount, 0, ',', '.');
}

function makeOrderNumber(): string
{
    return 'PPF-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
}

function normalizeCurrency(string $currency): string
{
    $cur = strtoupper(trim($currency));
    return in_array($cur, ['IDR', 'USD'], true) ? $cur : 'IDR';
}

function isDiscountCurrentlyActiveCheckout(array $item): bool
{
    if ((int)($item['is_discount_active'] ?? 0) !== 1) return false;
    if ((float)($item['discount_percent'] ?? 0) <= 0)  return false;
    $now = time();
    if (!empty($item['discount_start_at'])) {
        $s = strtotime((string)$item['discount_start_at']);
        if ($s !== false && $now < $s) return false;
    }
    if (!empty($item['discount_end_at'])) {
        $e = strtotime((string)$item['discount_end_at']);
        if ($e !== false && $now > $e) return false;
    }
    return true;
}

function getProductSizeRow(PDO $pdo, string $slug, int $productSizeId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT p.id AS product_id, p.name, p.slug, p.thumbnail, p.price_idr, p.price_usd,
                p.discount_percent, p.discount_start_at, p.discount_end_at, p.is_discount_active,
                COALESCE(c.slug,\'fashion\') AS category_slug,
                ps.id AS product_size_id, ps.stock, ps.is_active, s.name AS size_name
         FROM products p
         INNER JOIN product_sizes ps ON ps.product_id = p.id
         INNER JOIN sizes s ON s.id = ps.size_id
         LEFT JOIN categories c ON c.id = p.category_id
         WHERE p.slug = :slug AND ps.id = :product_size_id AND p.is_active = 1
         LIMIT 1'
    );
    $stmt->execute(['slug' => $slug, 'product_size_id' => $productSizeId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return ($row && (int)$row['is_active'] === 1) ? $row : null;
}

function getProductSizeById(PDO $pdo, int $productSizeId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT p.id AS product_id, p.name, p.slug, p.thumbnail, p.price_idr, p.price_usd,
                p.discount_percent, p.discount_start_at, p.discount_end_at, p.is_discount_active,
                COALESCE(c.slug,\'fashion\') AS category_slug,
                ps.id AS product_size_id, ps.stock, ps.is_active, s.name AS size_name
         FROM product_sizes ps
         INNER JOIN products p ON p.id = ps.product_id
         INNER JOIN sizes s ON s.id = ps.size_id
         LEFT JOIN categories c ON c.id = p.category_id
         WHERE ps.id = :product_size_id AND p.is_active = 1
         LIMIT 1'
    );
    $stmt->execute(['product_size_id' => $productSizeId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return ($row && (int)$row['is_active'] === 1) ? $row : null;
}

function getPriceByCurrency(array $item, string $currency): float
{
    if ($currency === 'USD') {
        $usd = (float)($item['price_usd'] ?? 0);
        if ($usd > 0) {
            $base = $usd;
        } else {
            $usdRateFromIdr = defined('USD_RATE_FROM_IDR') ? (float)constant('USD_RATE_FROM_IDR') : 16000;
            $base = (float)($item['price_idr'] ?? 0) / $usdRateFromIdr;
        }
    } else {
        $base = (float)($item['price_idr'] ?? 0);
    }

    if (isDiscountCurrentlyActiveCheckout($item)) {
        $base = max($base - ($base * ((float)($item['discount_percent'] ?? 0) / 100)), 0);
    }

    return $base;
}

function seedGuestCartFromQuery(PDO $pdo): void
{
    if (!isset($_GET['guest']) || $_GET['guest'] !== '1') return;
    $productSlug = trim((string)($_GET['product'] ?? ''));
    $sizeId      = (int)($_GET['size_id'] ?? 0);
    $qty         = (int)($_GET['qty'] ?? 1);
    
    $currency    = normalizeCurrency((string)($_GET['currency'] ?? ($_SESSION['currency'] ?? 'IDR')));
    if ($productSlug === '' || $sizeId <= 0 || $qty <= 0) return;
    $row = getProductSizeRow($pdo, $productSlug, $sizeId);
    if (!$row || (int)$row['stock'] <= 0) return;
    $qty = min($qty, (int)$row['stock']);
    if (!isset($_SESSION['guest_cart']) || !is_array($_SESSION['guest_cart'])) $_SESSION['guest_cart'] = [];
    $found = false;
    foreach ($_SESSION['guest_cart'] as &$ci) {
        if ((int)($ci['product_id'] ?? 0) === (int)$row['product_id'] &&
            (int)($ci['product_size_id'] ?? 0) === (int)$row['product_size_id'] &&
            strtoupper((string)($ci['currency'] ?? 'IDR')) === $currency) {
            $ci['quantity'] = min((int)$ci['quantity'] + $qty, (int)$row['stock']);
            $found = true; break;
        }
    }
    unset($ci);
    if (!$found) $_SESSION['guest_cart'][] = [
        'product_id' => (int)$row['product_id'], 'product_size_id' => (int)$row['product_size_id'],
        'slug' => $row['slug'], 'quantity' => $qty, 'currency' => $currency,
    ];
}

function getGuestCartItemsFromSession(PDO $pdo): array
{
    global $currentCurrency;
    $activeCurrency = normalizeCurrency($currentCurrency);
    $sessionCart = $_SESSION['guest_cart'] ?? [];
    if (!is_array($sessionCart) || !$sessionCart) return [];
    $items = [];
    foreach ($sessionCart as $si) {
        $slug = trim((string)($si['slug'] ?? '')); $psid = (int)($si['product_size_id'] ?? 0);
        $qty  = (int)($si['quantity'] ?? 0); $cur = $activeCurrency;
        if ($slug === '' || $psid <= 0 || $qty <= 0) continue;
        $row = getProductSizeRow($pdo, $slug, $psid);
        if (!$row || (int)$row['stock'] <= 0) continue;
        $qty   = min($qty, (int)$row['stock']);
        $price = getPriceByCurrency($row, $cur);
        $items[] = ['cart_item_id' => null, 'product_id' => (int)$row['product_id'],
            'product_size_id' => (int)$row['product_size_id'], 'name' => $row['name'],
            'slug' => $row['slug'], 'thumbnail' => $row['thumbnail'], 'size_name' => $row['size_name'],
            'category_slug' => $row['category_slug'] ?? 'fashion', 'quantity' => $qty,
            'price' => $price, 'currency' => $cur, 'line_total' => $price * $qty, 'stock' => (int)$row['stock']];
    }
    return $items;
}

function getBuyNowItemsFromSession(PDO $pdo): array
{
    global $currentCurrency;
    $activeCurrency = normalizeCurrency($currentCurrency);

    $bn = $_SESSION['buy_now'] ?? [];
    if (!is_array($bn) || !$bn) return [];
    $pid = (int)($bn['product_id'] ?? 0); $psid = (int)($bn['product_size_id'] ?? 0);
    $qty = (int)($bn['quantity'] ?? 0); $cur = $activeCurrency;
    if ($pid <= 0 || $psid <= 0 || $qty <= 0) return [];
    $row = getProductSizeById($pdo, $psid);
    if (!$row || (int)$row['product_id'] !== $pid || (int)$row['stock'] <= 0) return [];
    $qty = min($qty, (int)$row['stock']); $_SESSION['buy_now']['quantity'] = $qty;
    $price = getPriceByCurrency($row, $cur);
    return [['cart_item_id' => null, 'product_id' => (int)$row['product_id'],
        'product_size_id' => (int)$row['product_size_id'], 'name' => $row['name'],
        'slug' => $row['slug'], 'thumbnail' => $row['thumbnail'], 'size_name' => $row['size_name'],
        'category_slug' => $row['category_slug'] ?? 'fashion', 'quantity' => $qty,
        'price' => $price, 'currency' => $cur, 'line_total' => $price * $qty, 'stock' => (int)$row['stock']]];
}

function getMemberCartItems(PDO $pdo, int $userId): array
{
    global $currentCurrency;
    $cartStmt = $pdo->prepare('SELECT id FROM carts WHERE user_id=:uid AND status=:s LIMIT 1');
    $cartStmt->execute(['uid' => $userId, 's' => 'active']);
    $cart = $cartStmt->fetch(PDO::FETCH_ASSOC);
    if (!$cart) return [];

    $stmt = $pdo->prepare(
        'SELECT ci.id AS cart_item_id, ci.product_id, ci.product_size_id, ci.quantity,
                p.name, p.slug, p.thumbnail, p.price_idr, p.price_usd,
                p.discount_percent, p.discount_start_at, p.discount_end_at, p.is_discount_active,
                s.name AS size_name, COALESCE(c.slug,\'fashion\') AS category_slug,
                ps.stock
         FROM cart_items ci
         INNER JOIN products p ON p.id=ci.product_id
         LEFT JOIN product_sizes ps ON ps.id=ci.product_size_id
         LEFT JOIN sizes s ON s.id=ps.size_id
         LEFT JOIN categories c ON c.id=p.category_id
         WHERE ci.cart_id=:cid ORDER BY ci.id DESC'
    );
    $stmt->execute(['cid' => $cart['id']]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($items as &$item) {
        $price = getPriceByCurrency($item, $currentCurrency);
        $item['line_total'] = (float)$price * (int)$item['quantity'];
        $item['currency'] = $currentCurrency;
        $item['price'] = $price;
        $item['stock'] = (int)$item['stock'];
    }
    unset($item);
    return $items;
}

function validateCheckoutStock(PDO $pdo, array $cartItems): void
{
    foreach ($cartItems as $item) {
        $psid = (int)($item['product_size_id'] ?? 0); $qty = (int)($item['quantity'] ?? 0);
        if ($psid <= 0 || $qty <= 0) throw new Exception('Invalid checkout item detected.');
        $row = getProductSizeById($pdo, $psid);
        if (!$row) throw new Exception('Selected size no longer available for ' . $item['name'] . '.');
        if ((int)$row['stock'] < $qty) throw new Exception('Stock not enough for ' . $item['name'] . '.');
    }
}

/* ── state ───────────────────────────────────────────── */
$isLoggedIn = isset($_SESSION['user']['id']);
$userId     = $isLoggedIn ? (int)$_SESSION['user']['id'] : null;
$userData   = $_SESSION['user'] ?? [];

$checkoutMode = strtolower(trim((string)($_POST['checkout_mode'] ?? $_GET['mode'] ?? 'cart')));
if ($checkoutMode !== 'buy_now') $checkoutMode = 'cart';

/* ════════════════════════════════════════════════════════════
   AJAX HANDLER: UPDATE QUANTITY LANGSUNG DI HALAMAN CHECKOUT
═══════════════════════════════════════════════════════════════ */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_update_qty'])) {
    header('Content-Type: application/json');
    $psid = (int)($_POST['product_size_id'] ?? 0);
    $newQty = (int)($_POST['qty'] ?? 0);

    if ($psid <= 0 || $newQty < 1) {
        echo json_encode(['success' => false, 'message' => 'Invalid quantity.']);
        exit;
    }

    $row = getProductSizeById($pdo, $psid);
    if (!$row || $row['stock'] < $newQty) {
        echo json_encode(['success' => false, 'message' => 'Max stock is ' . ($row['stock'] ?? 0)]);
        exit;
    }

    if ($checkoutMode === 'buy_now') {
        if (isset($_SESSION['buy_now']) && (int)$_SESSION['buy_now']['product_size_id'] === $psid) {
            $_SESSION['buy_now']['quantity'] = $newQty;
        }
    } else {
        if ($isLoggedIn) {
            $cartStmt = $pdo->prepare('SELECT id FROM carts WHERE user_id=:uid AND status=:s LIMIT 1');
            $cartStmt->execute(['uid' => $userId, 's' => 'active']);
            $cart = $cartStmt->fetch(PDO::FETCH_ASSOC);
            if ($cart) {
                $upd = $pdo->prepare('UPDATE cart_items SET quantity=:qty WHERE cart_id=:cid AND product_size_id=:psid');
                $upd->execute(['qty' => $newQty, 'cid' => $cart['id'], 'psid' => $psid]);
            }
        } else {
            if (isset($_SESSION['guest_cart'])) {
                foreach ($_SESSION['guest_cart'] as &$ci) {
                    if ((int)($ci['product_size_id'] ?? 0) === $psid) {
                        $ci['quantity'] = $newQty;
                        break;
                    }
                }
                unset($ci);
            }
        }
    }

    $cartItemsUpdated = $checkoutMode === 'buy_now'
        ? getBuyNowItemsFromSession($pdo)
        : ($isLoggedIn ? getMemberCartItems($pdo, $userId) : getGuestCartItemsFromSession($pdo));

    $newSubtotal = 0.0;
    $newLineTotal = 0.0;
    foreach ($cartItemsUpdated as $it) {
        $newSubtotal += (float)$it['line_total'];
        if ((int)$it['product_size_id'] === $psid) {
            $newLineTotal = (float)$it['line_total'];
        }
    }

    echo json_encode([
        'success' => true,
        'new_qty' => $newQty,
        'new_line_total' => $newLineTotal,
        'new_subtotal' => $newSubtotal
    ]);
    exit;
}
/* ════════════════════════════════════════════════════════════ */

/* ════════════════════════════════════════════════════════════
   AJAX HANDLER: HAPUS ITEM DARI CHECKOUT
═══════════════════════════════════════════════════════════════ */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_remove_item'])) {
    header('Content-Type: application/json');
    $psid = (int)($_POST['product_size_id'] ?? 0);

    if ($psid > 0) {
        if ($checkoutMode === 'buy_now') {
            unset($_SESSION['buy_now']);
        } else {
            if ($isLoggedIn) {
                $cartStmt = $pdo->prepare('SELECT id FROM carts WHERE user_id=:uid AND status=:s LIMIT 1');
                $cartStmt->execute(['uid' => $userId, 's' => 'active']);
                $cart = $cartStmt->fetch(PDO::FETCH_ASSOC);
                if ($cart) {
                    $del = $pdo->prepare('DELETE FROM cart_items WHERE cart_id=:cid AND product_size_id=:psid');
                    $del->execute(['cid' => $cart['id'], 'psid' => $psid]);
                }
            } else {
                if (isset($_SESSION['guest_cart'])) {
                    foreach ($_SESSION['guest_cart'] as $k => $ci) {
                        if ((int)($ci['product_size_id'] ?? 0) === $psid) {
                            unset($_SESSION['guest_cart'][$k]);
                        }
                    }
                    $_SESSION['guest_cart'] = array_values($_SESSION['guest_cart']);
                }
            }
        }
    }

    echo json_encode(['success' => true]);
    exit;
}
/* ════════════════════════════════════════════════════════════ */

if (!$isLoggedIn && $checkoutMode === 'cart') seedGuestCartFromQuery($pdo);

$cartItems = $checkoutMode === 'buy_now'
    ? getBuyNowItemsFromSession($pdo)
    : ($isLoggedIn ? getMemberCartItems($pdo, $userId) : getGuestCartItemsFromSession($pdo));

$subtotal = 0.0; $currency = $currentCurrency;
foreach ($cartItems as $item) { $subtotal += (float)$item['line_total']; }

// Rate konversi USD (1 USD = ... IDR) — sinkron dengan JS
$usdRateFromIdr = defined('USD_RATE_FROM_IDR') ? (float)constant('USD_RATE_FROM_IDR') : 16000;

$message = ''; $error = '';
$selectedShippingCost = 0.0;
$grandTotal = $subtotal;

$form = [
    'full_name' => $userData['full_name'] ?? '', 'email' => $userData['email'] ?? '',
    'phone' => '', 'shipping_mode' => 'domestic', 'country_code' => 'ID',
    'country_name' => 'Indonesia', 'address_line_1' => '', 'address_line_2' => '',
    'city' => '', 'state' => '', 'postal_code' => '',
    'courier_code' => '', 'courier_service' => '', 'shipping_cost' => '0', 'notes' => '',
];

// Pastikan proses checkout hanya jalan jika POST biasa (bukan request AJAX qty / hapus)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['ajax_update_qty']) && !isset($_POST['ajax_remove_item'])) {
    foreach ($form as $key => $value) $form[$key] = trim((string)($_POST[$key] ?? ''));
    $selectedShippingCost = (float)$form['shipping_cost'];
    $grandTotal = $subtotal + $selectedShippingCost;
    $shippingCostIdr = (float)($_POST['shipping_cost_idr'] ?? 0);

    if (!$cartItems) {
        $error = 'No items available for checkout.';
    } elseif ($form['full_name'] === '' || $form['email'] === '' || $form['phone'] === '' ||
              $form['country_code'] === '' || $form['address_line_1'] === '' ||
              $form['city'] === '' || $form['postal_code'] === '') {
        $error = 'Please complete all required fields.';
    } elseif ($form['courier_code'] === '' || $form['courier_service'] === '') {
        $error = 'Please calculate shipping and choose a courier service.';
    } elseif (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif ($selectedShippingCost < 0) {
        $error = 'Invalid shipping amount.';
    } else {
        try {
            validateCheckoutStock($pdo, $cartItems);
            $pdo->beginTransaction();
            $orderNumber = makeOrderNumber();

            $pdo->prepare(
                'INSERT INTO orders (order_number,user_id,customer_type,full_name,email,phone,
                 country_code,country_name,address_line_1,address_line_2,city,state,postal_code,
                 courier_code,courier_service,currency,subtotal,shipping_cost,grand_total,
                 payment_provider,payment_status,fulfillment_status,notes)
                 VALUES (:on,:uid,:ct,:fn,:em,:ph,:cc,:cn,:a1,:a2,:ci,:st,:pc,:coc,:cs,:cur,
                         :sub,:sc,:gt,:pp,:ps,:fs,:no)'
            )->execute([
                'on' => $orderNumber, 'uid' => $userId,
                'ct' => $isLoggedIn ? 'member' : 'guest',
                'fn' => $form['full_name'], 'em' => $form['email'], 'ph' => $form['phone'],
                'cc' => $form['country_code'], 'cn' => $form['country_name'],
                'a1' => $form['address_line_1'],
                'a2' => $form['address_line_2'] !== '' ? $form['address_line_2'] : null,
                'ci' => $form['city'],
                'st' => $form['state'] !== '' ? $form['state'] : null,
                'pc' => $form['postal_code'], 'coc' => $form['courier_code'],
                'cs' => $form['courier_service'], 'cur' => $currency,
                'sub' => $subtotal, 'sc' => $selectedShippingCost, 'gt' => $grandTotal,
                'pp' => 'manual_transfer', 'ps' => 'pending', 'fs' => 'pending',
                'no' => $form['notes'] !== '' ? $form['notes'] : null,
            ]);
            $orderId = (int)$pdo->lastInsertId();

            $insertItem = $pdo->prepare(
                'INSERT INTO order_items (order_id,product_id,product_size_id,product_name,
                 product_slug,size_name,quantity,price,line_total,thumbnail)
                 VALUES (:oid,:pid,:psid,:pn,:ps,:sn,:qty,:pr,:lt,:th)'
            );
            foreach ($cartItems as $item) {
                $insertItem->execute([
                    'oid' => $orderId, 'pid' => $item['product_id'],
                    'psid' => $item['product_size_id'], 'pn' => $item['name'],
                    'ps' => $item['slug'],
                    'sn' => $item['size_name'] !== '' ? $item['size_name'] : null,
                    'qty' => $item['quantity'], 'pr' => $item['price'],
                    'lt' => $item['line_total'], 'th' => $item['thumbnail'],
                ]);
            }
            $pdo->prepare(
                'INSERT INTO order_status_logs (order_id,status_type,status_value,notes)
                 VALUES (:oid,:st,:sv,:n)'
            )->execute(['oid' => $orderId, 'st' => 'payment', 'sv' => 'pending',
                        'n' => 'Order created. Waiting for manual transfer.']);
            $pdo->commit();

            if ($checkoutMode === 'buy_now') unset($_SESSION['buy_now']);
            elseif (!$isLoggedIn) $_SESSION['guest_cart'] = [];

            header('Location: payment.php?order=' . urlencode($orderNumber));
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = 'Failed to create order: ' . $e->getMessage();
        }
    }
}

$domesticCouriers      = ['jne' => 'JNE', 'jnt' => 'JNT'];
$internationalCouriers = ['pos' => 'POS Indonesia'];
$isBuyNow  = $checkoutMode === 'buy_now';
$pageTitle = $isBuyNow ? 'Checkout Now' : 'Checkout';

$backToProductUrl = 'shop.php';
if (!empty($cartItems)) {
    $first = $cartItems[0];
    $firstSlug = (string)($first['slug'] ?? '');
    if ($firstSlug !== '') {
        $backToProductUrl = 'product.php?slug=' . urlencode($firstSlug)
            . ($currentCurrency === 'USD' ? '&currency=USD' : '');
    }
} elseif ($currentCurrency === 'USD') {
    $backToProductUrl = 'shop.php?currency=USD';
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= htmlspecialchars($pageTitle) ?> — <?= htmlspecialchars($brandName) ?></title>
  <style>
@import url('https://fonts.googleapis.com/css2?family=JetBrains+Mono:ital,wght@0,100..800;1,100..800&display=swap');
/* ── reset ───────────────────────────────────────────── */
*{margin:0;padding:0;box-sizing:border-box}
html{scroll-behavior:smooth}
body{background:#fff;color:#111;font-family:'JetBrains Mono',monospace;text-transform:uppercase;animation:pageFadeIn .4s ease forwards;letter-spacing:.04em}
a{color:inherit;text-decoration:none}
img{display:block}
button,input,select,textarea{font:inherit}
button{cursor:pointer}

/* ── NAVBAR ──────────────────────────────────────────── */
.navbar{width:100%;height:44px;background:#fff;display:flex;align-items:center;justify-content:space-between;padding:0 28px;position:sticky;top:0;z-index:60;border-bottom:1px solid #f0f0f0}
.nav-left{display:flex;align-items:center}
.nav-center{position:absolute;left:50%;transform:translateX(-50%);display:flex;align-items:center}
.nav-right{display:flex;align-items:center;gap:20px}
.brand-mark img{height:32px;width:auto;display:block;border-radius:50%}
.nav-btn{background:none;border:none;font-size:10px;letter-spacing:.12em;color:#111;cursor:pointer;text-transform:uppercase}
.nav-count{font-size:10px;letter-spacing:.08em;color:#888}

/* ── BREADCRUMB ──────────────────────────────────────── */
.breadcrumb{padding:8px 28px;font-size:9px;letter-spacing:.1em;color:#bbb;display:flex;gap:8px;align-items:center;border-bottom:1px solid #f0f0f0}
.breadcrumb a{color:#bbb;transition:color .15s}
.breadcrumb a:hover{color:#111}

/* ── SECTION HEAD ────────────────────────────────────── */
.section-head{display:flex;justify-content:space-between;align-items:center;padding:14px 28px;font-size:10px;letter-spacing:.1em;border-bottom:1px solid #f0f0f0;border-top:1px solid #f0f0f0}

/* ── NOTICE ──────────────────────────────────────────── */
.notice{padding:12px 28px;font-size:10px;letter-spacing:.06em;text-transform:none;line-height:1.6;border-bottom:1px solid #f0f0f0}
.notice.error{color:#c0392b;background:#fdf0f0}
.notice.success{color:#2e7d32;background:#f0f7f0}

/* ── CHECKOUT LAYOUT ─────────────────────────────────── */
.checkout-wrapper{display:grid;grid-template-columns:1fr 340px;border-top:none}
.left-col{border-right:1px solid #f0f0f0}
.right-col{position:sticky;top:44px;height:fit-content;max-height:calc(100vh - 44px);overflow-y:auto}

/* ── PANELS ──────────────────────────────────────────── */
.panel{border-bottom:1px solid #f0f0f0}
.panel-head{display:flex;justify-content:space-between;align-items:center;padding:14px 28px;font-size:10px;letter-spacing:.1em;border-bottom:1px solid #f0f0f0}
.panel-step{color:#bbb}
.panel-title{color:#111}
.panel-body{padding:24px 28px}

/* ── FORM ────────────────────────────────────────────── */
.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.field{display:flex;flex-direction:column;gap:6px}
.field-full{grid-column:1/-1;display:flex;flex-direction:column;gap:6px}
.field label,.field-full label{font-size:9px;letter-spacing:.12em;color:#888}
.required-star{color:#c0392b}
.field input,.field-full input,.field select,.field-full select{width:100%;height:40px;border:1px solid #ddd;background:#fff;padding:0 12px;outline:none;color:#111;font-size:11px;letter-spacing:.04em;text-transform:none;transition:border-color .2s;border-radius:0;-webkit-appearance:none}
.field-full textarea{width:100%;border:1px solid #ddd;background:#fff;padding:12px;outline:none;color:#111;font-size:11px;letter-spacing:.04em;text-transform:none;transition:border-color .2s;border-radius:0;min-height:80px;resize:vertical}
.field input:focus,.field-full input:focus,.field select:focus,.field-full select:focus,.field-full textarea:focus{border-color:#111}
.field input::placeholder,.field-full input::placeholder,.field-full textarea::placeholder{color:#ccc;text-transform:uppercase;font-size:9px;letter-spacing:.1em}
select{cursor:pointer}
.field-hint{font-size:9px;color:#bbb;text-transform:none;letter-spacing:.04em;line-height:1.6;margin-top:2px}

/* ── SHIPPING ────────────────────────────────────────── */
.shipping-options-box{border:1px solid #f0f0f0;padding:14px;font-size:9px;color:#bbb;text-transform:none;letter-spacing:.06em;line-height:1.6;min-height:56px}
.shipping-option{display:flex;justify-content:space-between;align-items:center;padding:12px;margin-bottom:8px;border:1px solid #f0f0f0;cursor:pointer;transition:border-color .15s}
.shipping-option:last-child{margin-bottom:0}
.shipping-option:hover{border-color:#111}
.shipping-option input[type=radio]{width:14px;height:14px;accent-color:#111;cursor:pointer;flex-shrink:0}
.shipping-option-left{display:flex;align-items:center;gap:10px}
.shipping-service-name{font-size:10px;letter-spacing:.08em;margin-bottom:2px}
.shipping-service-price{font-size:10px;letter-spacing:.06em}
.shipping-service-etd{font-size:9px;color:#888;letter-spacing:.04em;text-transform:none;margin-top:2px}
.shipping-courier-badge{font-size:9px;letter-spacing:.1em;padding:2px 7px;border:1px solid #ddd;color:#888}

/* ── BUTTONS ─────────────────────────────────────────── */
.btn-primary{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:44px;padding:0 28px;background:#111;color:#fff;border:none;font-size:10px;letter-spacing:.14em;cursor:pointer;transition:background .15s;text-transform:uppercase}
.btn-primary:hover{background:#000}
.btn-primary:disabled{background:#ddd;cursor:not-allowed}
.btn-secondary{display:inline-flex;align-items:center;justify-content:center;min-height:40px;padding:0 18px;background:transparent;color:#111;border:1px solid #ddd;font-size:10px;letter-spacing:.1em;cursor:pointer;transition:border-color .15s;text-transform:uppercase}
.btn-secondary:hover{border-color:#111}
.form-actions{display:flex;gap:12px;margin-top:20px;align-items:center;flex-wrap:wrap}
.secure-note{display:flex;align-items:center;gap:8px;font-size:9px;color:#bbb;letter-spacing:.04em;text-transform:none;margin-top:12px;line-height:1.5}

/* ── ORDER SUMMARY ───────────────────────────────────── */
.summary-head{display:flex;justify-content:space-between;align-items:center;padding:14px 28px;font-size:10px;letter-spacing:.1em;border-bottom:1px solid #f0f0f0}
.summary-total-live{font-size:11px;letter-spacing:.06em;color:#111}
.summary-body{padding:20px 28px}
.cart-item-row{display:grid;gap:14px;padding:14px 0;border-bottom:1px solid #f0f0f0;align-items:start}
.cart-item-row:last-child{border-bottom:none}
.cart-thumb{width:60px;height:76px;object-fit:cover;background:#f4f4f2}
.cart-item-name{font-size:10px;letter-spacing:.06em;margin-bottom:4px;line-height:1.4}
.cart-item-meta{font-size:9px;color:#888;letter-spacing:.04em;text-transform:none;line-height:1.5}
.cart-item-price{font-size:10px;letter-spacing:.06em;margin-top:6px}

/* ── QTY & REMOVE CONTROLS ADDED IN CHECKOUT ─────────── */
.checkout-qty-ctrl { display:flex; align-items:center; gap:8px; margin-top:8px; }
.checkout-qty-ctrl button { width:22px; height:22px; border:1px solid #ddd; background:transparent; font-size:14px; display:flex; align-items:center; justify-content:center; color:#111; cursor:pointer; }
.checkout-qty-ctrl button:hover:not(:disabled) { border-color:#111; background:#f9f9f9; }
.checkout-qty-ctrl button:disabled { opacity: 0.4; cursor: not-allowed; }
.checkout-qty-ctrl span { font-size:10px; min-width:18px; text-align:center; }

.cart-item-remove-checkout { background: transparent; border: none; color: #ccc; font-size: 16px; cursor: pointer; line-height: 1; padding: 4px; transition: color 0.2s;}
.cart-item-remove-checkout:hover { color: #c0392b; }

.totals-block{border-top:1px solid #f0f0f0;margin-top:14px;padding-top:14px}
.total-row{display:flex;justify-content:space-between;font-size:10px;padding:5px 0;color:#888;letter-spacing:.06em}
.total-row.grand{color:#111;padding-top:12px;border-top:1px solid #f0f0f0;margin-top:8px;letter-spacing:.08em}
.summary-note{margin-top:12px;font-size:9px;color:#bbb;text-transform:none;letter-spacing:.04em;line-height:1.6}
.empty-cart{padding:40px 0;font-size:10px;color:#bbb;text-align:center;letter-spacing:.08em}

/* ── TOAST ───────────────────────────────────────────── */
.toast-container{position:fixed;bottom:24px;right:24px;z-index:200;display:flex;flex-direction:column;gap:6px;pointer-events:none}
.toast{background:#111;color:#fff;padding:10px 16px;font-size:10px;letter-spacing:.1em;opacity:0;transform:translateY(8px);transition:opacity .2s,transform .2s;pointer-events:none;max-width:260px}
.toast.show{opacity:1;transform:translateY(0)}

/* ── FOOTER ──────────────────────────────────────────── */
.footer{padding:28px;border-top:1px solid #f0f0f0}
.footer-copy{font-size:9px;color:#bbb;letter-spacing:.08em;text-transform:none;text-align:center}

/* ── RESPONSIVE ──────────────────────────────────────── */
@media(max-width:900px){
  .checkout-wrapper{grid-template-columns:1fr}
  .left-col{border-right:none}
  .right-col{position:static;max-height:none;border-top:1px solid #f0f0f0}
}
@media(max-width:560px){
  .navbar{padding:0 18px}
  .breadcrumb{padding:8px 18px}
  .section-head{padding:12px 18px}
  .panel-head{padding:12px 18px}
  .panel-body{padding:18px 18px}
  .summary-head{padding:12px 18px}
  .summary-body{padding:16px 18px}
  .notice{padding:10px 18px}
  .form-grid{grid-template-columns:1fr}
  .field-full{grid-column:1}
  .form-actions{flex-direction:column;align-items:stretch}
  .form-actions .btn-primary,.form-actions .btn-secondary{width:100%;justify-content:center}
  .toast-container{right:12px;bottom:12px;left:12px}
  .toast{max-width:100%}
  .footer{padding:20px 18px}
}

@keyframes pageFadeIn{from{opacity:0}to{opacity:1}}
  </style>
</head>
<body>
  <?php if (file_exists(__DIR__ . '/loader.php')) include_once 'loader.php'; ?>

  <div class="toast-container" id="toastContainer" aria-live="polite"></div>

  <!-- ── NAVBAR ──────────────────────────────────────── -->
  <header class="navbar">
    <div class="nav-left">
      <a href="<?= htmlspecialchars($backToProductUrl) ?>" class="nav-btn">← Product</a>
    </div>

    <div class="nav-center">
      <a href="index.php" class="brand-mark">
        <img src="<?= htmlspecialchars($brandLogo) ?>" alt="<?= htmlspecialchars($brandName) ?>">
      </a>
    </div>

    <div class="nav-right">
      <span class="nav-count"><span id="cartCountHeader"><?= count($cartItems) ?></span> Item(s)</span>
    </div>
  </header>

  <!-- ── BREADCRUMB ──────────────────────────────────── -->
  <nav class="breadcrumb" aria-label="Breadcrumb">
    <a href="index.php">Home</a>
    <span>›</span>
    <a href="<?= htmlspecialchars($backToProductUrl) ?>">Product</a>
    <span>›</span>
    <strong><?= htmlspecialchars($pageTitle) ?></strong>
  </nav>

  <!-- ── SECTION HEAD ────────────────────────────────── -->
  <div class="section-head">
    <span><?= htmlspecialchars($pageTitle) ?></span>
    <span id="heroGrandTotalTop"><?= htmlspecialchars(moneyFormatCheckout($grandTotal, $currency)) ?></span>
  </div>

  <!-- ── NOTICES ─────────────────────────────────────── -->
  <?php if ($error !== ''): ?>
    <div class="notice error" role="alert"><?= htmlspecialchars($error) ?></div>
  <?php endif; ?>
  <?php if ($message !== ''): ?>
    <div class="notice success" role="status"><?= htmlspecialchars($message) ?></div>
  <?php endif; ?>

  <!-- ── CHECKOUT WRAPPER ────────────────────────────── -->
  <div class="checkout-wrapper">

    <!-- ── LEFT: FORM ─────────────────────────────────── -->
    <div class="left-col">

      <!-- Contact -->
      <section class="panel" aria-label="Contact information">
        <div class="panel-head">
          <span class="panel-step">01</span>
          <span class="panel-title">Contact</span>
        </div>
        <div class="panel-body">
          <form method="POST" action="checkout.php<?= $isBuyNow ? '?mode=buy_now' : '' ?><?= $currentCurrency === 'USD' ? ($isBuyNow ? '&' : '?').'currency=USD' : '' ?>" id="checkoutForm">
            <input type="hidden" name="checkout_mode" value="<?= htmlspecialchars($checkoutMode) ?>">
            <input type="hidden" name="currency" value="<?= htmlspecialchars($currentCurrency) ?>">
            <div class="form-grid">
              <div class="field">
                <label for="full_name">Full Name <span class="required-star">*</span></label>
                <input type="text" id="full_name" name="full_name" value="<?= htmlspecialchars($form['full_name']) ?>" placeholder="Your full name" autocomplete="name" required>
              </div>
              <div class="field">
                <label for="email">Email <span class="required-star">*</span></label>
                <input type="email" id="email" name="email" value="<?= htmlspecialchars($form['email']) ?>" placeholder="your@email.com" autocomplete="email" required>
              </div>
              <div class="field">
                <label for="phone">Phone <span class="required-star">*</span></label>
                <input type="text" id="phone" name="phone" value="<?= htmlspecialchars($form['phone']) ?>" placeholder="08xxxxxxxxxx" autocomplete="tel" required>
              </div>
              <div class="field">
                <label for="postal_code">Postal Code <span class="required-star">*</span></label>
                <input type="text" id="postal_code" name="postal_code" value="<?= htmlspecialchars($form['postal_code']) ?>" placeholder="12345" autocomplete="postal-code" required>
              </div>
            </div>
          </div>
        </section>

        <!-- Delivery Address -->
        <section class="panel" aria-label="Delivery address">
          <div class="panel-head">
            <span class="panel-step">02</span>
            <span class="panel-title">Delivery Address</span>
          </div>
          <div class="panel-body">
            <div class="form-grid">
              <div class="field">
                <label for="shipping_mode">Shipping Region <span class="required-star">*</span></label>
                <select id="shipping_mode" name="shipping_mode">
                  <option value="domestic" <?= $form['shipping_mode'] === 'domestic' ? 'selected' : '' ?>>Indonesia (Domestic)</option>
                  <option value="international" <?= $form['shipping_mode'] === 'international' ? 'selected' : '' ?>>International</option>
                </select>
              </div>
              <div class="field">
                <label for="destination_search" id="destinationSearchLabel">City / Destination <span class="required-star">*</span></label>
                <input type="text" id="destination_search" placeholder="Type to search...">
              </div>
              <div class="field-full">
                <label for="destination_select">Select Destination <span class="required-star">*</span></label>
                <select id="destination_select">
                  <option value="">Choose destination</option>
                </select>
                <p class="field-hint">Ensure your address is accurate — incorrect addresses may cause delivery failure.</p>
              </div>
              <div class="field-full">
                <label for="address_line_1">Address Line 1 <span class="required-star">*</span></label>
                <input type="text" id="address_line_1" name="address_line_1" value="<?= htmlspecialchars($form['address_line_1']) ?>" placeholder="Street, house/apartment number" autocomplete="address-line1" required>
              </div>
              <div class="field-full">
                <label for="address_line_2">Address Line 2</label>
                <input type="text" id="address_line_2" name="address_line_2" value="<?= htmlspecialchars($form['address_line_2']) ?>" placeholder="Building, floor, unit (optional)" autocomplete="address-line2">
              </div>
              <div class="field">
                <label for="city">City <span class="required-star">*</span></label>
                <input type="text" id="city" name="city" value="<?= htmlspecialchars($form['city']) ?>" placeholder="City" autocomplete="address-level2" required>
              </div>
              <div class="field">
                <label for="state">Province / State</label>
                <input type="text" id="state" name="state" value="<?= htmlspecialchars($form['state']) ?>" placeholder="Province (optional)" autocomplete="address-level1">
              </div>
            </div>
          </div>
        </section>

        <!-- Shipping Method -->
        <section class="panel" aria-label="Shipping method">
          <div class="panel-head">
            <span class="panel-step">03</span>
            <span class="panel-title">Shipping Method</span>
          </div>
          <div class="panel-body">
            <div class="form-grid">
              <div class="field">
                <label for="courier_picker">Courier <span class="required-star">*</span></label>
                <select id="courier_picker"></select>
              </div>
              <div class="field-full">
                <label>Available Services</label>
                <div id="shippingOptions" class="shipping-options-box">Select destination and courier to see shipping options.</div>
              </div>
              <div class="field-full">
                <label for="notes">Notes</label>
                <textarea id="notes" name="notes" placeholder="Special instructions, etc."><?= htmlspecialchars($form['notes']) ?></textarea>
              </div>
            </div>

            <!-- Hidden fields -->
            <input type="hidden" name="country_code"      id="country_code"      value="<?= htmlspecialchars($form['country_code']) ?>">
            <input type="hidden" name="country_name"      id="country_name"      value="<?= htmlspecialchars($form['country_name']) ?>">
            <input type="hidden" name="courier_code"      id="courier_code"      value="<?= htmlspecialchars($form['courier_code']) ?>">
            <input type="hidden" name="courier_service"   id="courier_service"   value="<?= htmlspecialchars($form['courier_service']) ?>">
            <input type="hidden" name="shipping_cost"     id="shipping_cost"     value="<?= htmlspecialchars($form['shipping_cost']) ?>">
            <input type="hidden" name="shipping_cost_idr" id="shipping_cost_idr" value="0">

            <div class="form-actions">
              <button type="submit" class="btn-primary" id="submitBtn">Proceed to Payment →</button>
              <a href="<?= htmlspecialchars($backToProductUrl) ?>" class="btn-secondary">← Back to Product</a>
            </div>
            <p class="secure-note">🔒 Your data is encrypted and secure. We never store your payment details.</p>
          </div>
        </section>
      </form><!-- closes form opened in contact panel -->

    </div>

    <!-- ── RIGHT: SUMMARY ─────────────────────────────── -->
    <aside class="right-col" aria-label="Order summary">
      <div class="summary-head">
        <span>Summary</span>
        <span class="summary-total-live" id="heroGrandTotal"><?= htmlspecialchars(moneyFormatCheckout($grandTotal, $currency)) ?></span>
      </div>
      <div class="summary-body">
        <?php if (!$cartItems): ?>
          <div class="empty-cart">No items in cart.</div>
        <?php else: ?>
          <?php foreach ($cartItems as $item): ?>
            <div class="cart-item-row" id="row_psid_<?= $item['product_size_id'] ?>" style="grid-template-columns: 60px 1fr auto;">
              <img class="cart-thumb"
                   src="<?= htmlspecialchars($item['thumbnail']) ?>"
                   alt="<?= htmlspecialchars($item['name']) ?>"
                   loading="lazy">
              <div>
                <div class="cart-item-name"><?= htmlspecialchars(strtoupper($item['name'])) ?></div>
                <?php if (strtolower((string)($item['category_slug'] ?? 'fashion')) === 'fashion'): ?>
                  <div class="cart-item-meta">Size: <?= htmlspecialchars((string)$item['size_name']) ?></div>
                <?php endif; ?>
                
                <!-- QTY Control Interaktif -->
                <div class="checkout-qty-ctrl">
                  <button type="button" aria-label="Decrease" 
                          onclick="updateCheckoutQty(<?= $item['product_size_id'] ?>, -1, <?= $item['stock'] ?>)">−</button>
                  <span id="qty_display_<?= $item['product_size_id'] ?>"><?= (int)$item['quantity'] ?></span>
                  <button type="button" aria-label="Increase" 
                          onclick="updateCheckoutQty(<?= $item['product_size_id'] ?>, 1, <?= $item['stock'] ?>)">+</button>
                </div>

                <div class="cart-item-price" id="line_total_display_<?= $item['product_size_id'] ?>">
                  <?= htmlspecialchars(moneyFormatCheckout((float)$item['line_total'], $item['currency'])) ?>
                </div>
              </div>
              
              <!-- TOMBOL HAPUS -->
              <button type="button" class="cart-item-remove-checkout" aria-label="Remove item" 
                      onclick="removeCheckoutItem(<?= $item['product_size_id'] ?>)">×</button>
            </div>
          <?php endforeach; ?>

          <div class="totals-block">
            <div class="total-row">
              <span>Subtotal</span>
              <span id="subtotalDisplay"><?= htmlspecialchars(moneyFormatCheckout($subtotal, $currency)) ?></span>
            </div>
            <div class="total-row">
              <span>Shipping</span>
              <span id="shippingDisplay"><?= htmlspecialchars(moneyFormatCheckout($selectedShippingCost, $currency)) ?></span>
            </div>
            <div class="total-row grand">
              <span>Total</span>
              <span id="grandTotalDisplay"><?= htmlspecialchars(moneyFormatCheckout($grandTotal, $currency)) ?></span>
            </div>
          </div>
          <p class="summary-note">Shipping cost updates after you select a courier service.</p>
        <?php endif; ?>
      </div>
    </aside>

  </div>

  <!-- ── FOOTER ──────────────────────────────────────── -->
  <footer class="footer" aria-label="Site footer">
    <p class="footer-copy">© 2025 PASTPRESENTFURTHER - VAT: 0607250040631 - S.L Village Klapanunggal Bogor West Java, 16871 • Development by Cantum Studio</p>
  </footer>

  <!-- ── JAVASCRIPT ──────────────────────────────────── -->
  <script>
  (function () {
    'use strict';

    /* ── toast ──────────────────────────────────────── */
    function showToast(msg) {
      const container = document.getElementById('toastContainer');
      const t = document.createElement('div');
      t.className = 'toast';
      t.textContent = msg;
      container.appendChild(t);
      requestAnimationFrame(() => { requestAnimationFrame(() => { t.classList.add('show'); }); });
      setTimeout(() => { t.classList.remove('show'); setTimeout(() => t.remove(), 250); }, 2600);
    }

    /* ── PHP vars ───────────────────────────────────── */
    let subtotal                = <?= json_encode((float)$subtotal) ?>;
    const currency              = <?= json_encode($currency) ?>;
    const USD_RATE_FROM_IDR     = <?= defined('USD_RATE_FROM_IDR') ? (float)constant('USD_RATE_FROM_IDR') : 16000 ?>;
    const domesticCouriers      = <?= json_encode($domesticCouriers) ?>;
    const internationalCouriers = <?= json_encode($internationalCouriers) ?>;

    /* ── DOM refs ───────────────────────────────────── */
    const shippingModeEl       = document.getElementById('shipping_mode');
    const destSearch           = document.getElementById('destination_search');
    const destSelect           = document.getElementById('destination_select');
    const courierPicker        = document.getElementById('courier_picker');
    const shippingOptionsEl    = document.getElementById('shippingOptions');
    const countryCodeInput     = document.getElementById('country_code');
    const countryNameInput     = document.getElementById('country_name');
    const courierCodeInput     = document.getElementById('courier_code');
    const courierServiceInput  = document.getElementById('courier_service');
    const shippingCostInput    = document.getElementById('shipping_cost');
    const shippingCostIdrInput = document.getElementById('shipping_cost_idr');
    const shippingDisplay      = document.getElementById('shippingDisplay');
    const grandTotalDisplay    = document.getElementById('grandTotalDisplay');
    const heroGrandTotal       = document.getElementById('heroGrandTotal');
    const heroGrandTotalTop    = document.getElementById('heroGrandTotalTop');
    const submitBtn            = document.getElementById('submitBtn');

    function formatCurrencyJS(amount) {
      if (currency === 'USD') {
        return '$' + Number(amount).toFixed(2);
      }
      return 'RP ' + Math.round(amount).toLocaleString('id-ID');
    }

    function convertFromIdr(amountIdr) {
      if (currency === 'USD') return Number(amountIdr) / USD_RATE_FROM_IDR;
      return Number(amountIdr);
    }

    function updateGrandTotal(shippingCostIdr) {
      const shippingConverted = convertFromIdr(shippingCostIdr);
      const subtotalConverted = subtotal; 
      const total = subtotalConverted + shippingConverted;
      shippingDisplay.textContent   = formatCurrencyJS(shippingConverted);
      grandTotalDisplay.textContent = formatCurrencyJS(total);
      heroGrandTotal.textContent    = formatCurrencyJS(total);
      if (heroGrandTotalTop) heroGrandTotalTop.textContent = formatCurrencyJS(total);
    }

    /* ── AJAX QTY UPDATE LOGIC ────────────────────────── */
    window.updateCheckoutQty = async function(psid, change, maxStock) {
        const displayEl = document.getElementById('qty_display_' + psid);
        if (!displayEl) return;
        
        const currentQty = parseInt(displayEl.textContent, 10) || 1;
        const newQty = currentQty + change;

        if (newQty < 1) return;
        if (newQty > maxStock) {
            showToast('Sisa stok hanya ' + maxStock);
            return;
        }

        const btnCtrl = displayEl.parentElement;
        const btns = btnCtrl.querySelectorAll('button');
        btns.forEach(b => b.disabled = true);
        displayEl.style.opacity = '0.5';

        const fd = new FormData();
        fd.append('ajax_update_qty', '1');
        fd.append('product_size_id', psid);
        fd.append('qty', newQty);
        fd.append('checkout_mode', document.querySelector('input[name="checkout_mode"]').value);

        try {
            const res = await fetch(window.location.href, { method: 'POST', body: fd });
            const data = await res.json();
            if (data.success) {
                displayEl.textContent = data.new_qty;
                document.getElementById('line_total_display_' + psid).textContent = formatCurrencyJS(data.new_line_total);

                subtotal = parseFloat(data.new_subtotal);
                document.getElementById('subtotalDisplay').textContent = formatCurrencyJS(subtotal);
                
                updateGrandTotal(Number(shippingCostIdrInput.value || 0));

                if (document.querySelector('input[name="checkout_mode"]').value !== 'buy_now') {
                    let lsCart = JSON.parse(localStorage.getItem('ppf_cart') || '[]');
                    let updated = false;
                    for (let i = 0; i < lsCart.length; i++) {
                        if (parseInt(lsCart[i].size_id) === parseInt(psid)) {
                            lsCart[i].qty = newQty;
                            updated = true;
                            break;
                        }
                    }
                    if (updated) {
                        localStorage.setItem('ppf_cart', JSON.stringify(lsCart));
                        const totalCount = lsCart.reduce((sum, item) => sum + item.qty, 0);
                        const hdrEl = document.getElementById('cartCountHeader');
                        if(hdrEl) hdrEl.textContent = totalCount;
                    }
                }
            } else {
                showToast(data.message || 'Update failed');
            }
        } catch (err) {
            showToast('Error connecting to server');
        } finally {
            btns.forEach(b => b.disabled = false);
            displayEl.style.opacity = '1';
        }
    };
    /* ─────────────────────────────────────────────────── */

    /* ── AJAX REMOVE ITEM LOGIC ───────────────────────── */
    window.removeCheckoutItem = async function(psid) {
        if (!confirm('Apakah Anda yakin ingin menghapus produk ini dari keranjang?')) return;
        
        const fd = new FormData();
        fd.append('ajax_remove_item', '1');
        fd.append('product_size_id', psid);
        fd.append('checkout_mode', document.querySelector('input[name="checkout_mode"]').value);

        try {
            const res = await fetch(window.location.href, { method: 'POST', body: fd });
            const data = await res.json();
            
            if (data.success) {
                if (document.querySelector('input[name="checkout_mode"]').value !== 'buy_now') {
                    let lsCart = JSON.parse(localStorage.getItem('ppf_cart') || '[]');
                    lsCart = lsCart.filter(item => parseInt(item.size_id) !== parseInt(psid));
                    localStorage.setItem('ppf_cart', JSON.stringify(lsCart));
                }
                
                window.location.reload();
            } else {
                showToast('Gagal menghapus produk.');
            }
        } catch (err) {
            showToast('Terjadi kesalahan server saat menghapus.');
        }
    };
    /* ─────────────────────────────────────────────────── */

    function renderCourierOptions() {
      const map = shippingModeEl.value === 'domestic' ? domesticCouriers : internationalCouriers;
      courierPicker.innerHTML = '<option value="">Select courier</option>';
      Object.entries(map).forEach(([code, label]) => {
        const o = document.createElement('option');
        o.value = code; o.textContent = label;
        courierPicker.appendChild(o);
      });
    }

    function resetShipping() {
      shippingOptionsEl.textContent = 'Select destination and courier to see shipping options.';
      courierCodeInput.value = ''; courierServiceInput.value = '';
      shippingCostInput.value = '0'; shippingCostIdrInput.value = '0';
      updateGrandTotal(0);
    }

    function updateModeUI() {
      const isDom = shippingModeEl.value === 'domestic';
      document.getElementById('destinationSearchLabel').textContent =
        (isDom ? 'City / District' : 'Country') + ' *';
      destSearch.placeholder = isDom ? 'Type city or district...' : 'Type country name...';
      if (isDom) { countryCodeInput.value = 'ID'; countryNameInput.value = 'Indonesia'; }
      else if (countryNameInput.value === 'Indonesia') { countryCodeInput.value = ''; countryNameInput.value = ''; }
      destSearch.value = '';
      destSelect.innerHTML = '<option value="">Choose destination</option>';
      renderCourierOptions();
      resetShipping();
    }

    async function loadDestinations() {
      if (destSearch.value.trim().length < 2) {
        destSelect.innerHTML = '<option value="">Type at least 2 characters</option>';
        return;
      }
      const endpoint = shippingModeEl.value === 'domestic'
        ? 'config/get-domestic-destinations.php'
        : 'config/get-international-destinations.php';
      try {
        const res    = await fetch(endpoint + '?search=' + encodeURIComponent(destSearch.value.trim()) + '&limit=10');
        const result = await res.json();
        if (!result.success) { destSelect.innerHTML = '<option value="">Error loading destination</option>'; return; }
        const rows = Array.isArray(result.raw?.data) ? result.raw.data : [];
        destSelect.innerHTML = '<option value="">Choose destination</option>';
        if (!rows.length) { destSelect.innerHTML = '<option value="">No result found</option>'; return; }
        rows.forEach(item => {
          const o = document.createElement('option');
          if (shippingModeEl.value === 'domestic') {
            const id    = item.id || item.subdistrict_id || item.destination_id || item.destination || '';
            const label = item.label || [item.subdistrict_name, item.district_name, item.city_name, item.province_name].filter(Boolean).join(', ') || 'Unknown';
            o.value = id; o.textContent = label; o.dataset.name = label;
          } else {
            o.value = item.country_id || '';
            o.textContent = item.country_name || 'Unknown';
            o.dataset.name = item.country_name || '';
          }
          destSelect.appendChild(o);
        });
      } catch {
        destSelect.innerHTML = '<option value="">Error loading destination</option>';
      }
    }

    destSelect.addEventListener('change', function () {
      const sel = this.options[this.selectedIndex];
      if (shippingModeEl.value === 'domestic') {
        countryCodeInput.value = 'ID'; countryNameInput.value = 'Indonesia';
      } else {
        countryCodeInput.value = sel.value || '';
        countryNameInput.value = sel.dataset.name || '';
      }
      calculateShipping();
    });

    courierPicker.addEventListener('change', calculateShipping);

    async function calculateShipping() {
      const destination = destSelect.value;
      const courier     = courierPicker.value;

      courierCodeInput.value = ''; courierServiceInput.value = '';
      shippingCostInput.value = '0'; shippingCostIdrInput.value = '0';
      updateGrandTotal(0);

      if (!destination || !courier) {
        shippingOptionsEl.textContent = 'Select destination and courier to see shipping options.';
        return;
      }

      shippingOptionsEl.innerHTML = '<span style="color:#bbb;font-size:9px;text-transform:none;letter-spacing:.04em">Loading shipping options...</span>';

      const endpoint = shippingModeEl.value === 'domestic'
        ? 'config/calculate-domestic-shipping.php'
        : 'config/calculate-shipping.php';

      const fd = new FormData();
      fd.append('destination', destination);
      fd.append('courier', courier);
      fd.append('weight', '1000');
      fd.append('price', 'lowest');

      try {
        const res     = await fetch(endpoint, { method: 'POST', body: fd });
        const rawText = await res.text();
        let result;
        try { result = JSON.parse(rawText); }
        catch { throw new Error('Server error — check shipping endpoint for PHP errors.'); }
        if (!result.success) throw new Error(result.message || 'Failed to calculate shipping.');

        const rows = Array.isArray(result.services) ? result.services : [];
        if (!rows.length) { shippingOptionsEl.textContent = 'No shipping services found.'; return; }

        shippingOptionsEl.innerHTML = '';
        rows.forEach((row, idx) => {
          const costIdr  = Number(row.cost || 0);
          const costShown = convertFromIdr(costIdr);
          const service  = row.service || 'Service';
          const etdText  = row.etd ? `<div class="shipping-service-etd">ETD: ${row.etd}</div>` : '';
          const wrapper  = document.createElement('label');
          wrapper.className = 'shipping-option';
          wrapper.innerHTML = `
            <div class="shipping-option-left">
              <input type="radio" class="shipping-radio" name="shipping_service_option" value="${idx}">
              <div>
                <div class="shipping-service-name">${service}</div>
                <div class="shipping-service-price">${formatCurrencyJS(costShown)}</div>
                ${etdText}
              </div>
            </div>
            <div class="shipping-courier-badge">${courier.toUpperCase()}</div>`;
          wrapper.querySelector('input').addEventListener('change', () => {
            courierCodeInput.value     = courier;
            courierServiceInput.value  = service;
            shippingCostIdrInput.value = costIdr;
            shippingCostInput.value    = currency === 'USD' ? costShown.toFixed(2) : costIdr;
            updateGrandTotal(costIdr);
            showToast(service + ' selected');
          });
          shippingOptionsEl.appendChild(wrapper);
        });
      } catch (err) {
        shippingOptionsEl.innerHTML = `<span style="color:#c0392b;font-size:10px;text-transform:none;letter-spacing:.04em">${err.message}</span>`;
        showToast(err.message);
      }
    }

    document.getElementById('checkoutForm').addEventListener('submit', function () {
      submitBtn.disabled = true;
      submitBtn.textContent = 'Processing...';
    });

    /* ── init ───────────────────────────────────────── */
    shippingModeEl.addEventListener('change', updateModeUI);
    destSearch.addEventListener('input', loadDestinations);
    updateModeUI();
    updateGrandTotal(Number(shippingCostInput.value || 0));

  })();
  </script>
</body>
</html>
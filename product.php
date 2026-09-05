<?php
session_start();

// Tangkap pilihan currency dari URL (sama seperti index.php)
if (isset($_GET['currency']) && in_array(strtoupper($_GET['currency']), ['IDR', 'USD'])) {
    $_SESSION['currency'] = strtoupper($_GET['currency']);
}

require_once __DIR__ . '/config/database.php';

$slug = isset($_GET['slug']) ? trim($_GET['slug']) : '';
if ($slug === '') { http_response_code(404); exit('Product not found.'); }

// FIX: $category dan $search sebelumnya tidak pernah didefinisikan di file ini,
// padahal dipakai di form search & currency dropdown menu mobile di bawah.
$category = isset($_GET['category']) ? trim($_GET['category']) : '';
$search   = isset($_GET['search']) ? trim($_GET['search']) : '';

/* ── brand constants (disamakan dengan index.php) ────── */
$brandName = 'PASTPRESENTFURTHER';
$brandLogo = '1122logoppfp.png';

// Default ke IDR jika belum ada session (sama seperti index.php)ac
$currentCurrency = $_SESSION['currency'] ?? 'IDR';

/* ── helpers (mendukung multi-currency) ──────────────── */
function formatCurrency(float $amount, string $currency = 'IDR'): string
{
    if ($currency === 'USD') {
        return '$' . number_format($amount, 2, '.', ',');
    }
    return 'RP ' . number_format($amount, 0, ',', '.');
}

function tableExistsProd(PDO $pdo, string $table): bool
{
    try { $s = $pdo->prepare("SHOW TABLES LIKE :t"); $s->execute(['t' => $table]); return (bool) $s->fetchColumn(); }
    catch (Throwable $e) { return false; }
}

function columnExistsProd(PDO $pdo, string $table, string $column): bool
{
    try {
        $s = $pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c"
        );
        $s->execute(['t' => $table, 'c' => $column]);
        return ((int) $s->fetchColumn()) > 0;
    } catch (Throwable $e) {
        return false;
    }
}

/* ── product query ───────────────────────────────────── */
$hasComparePriceIdr = columnExistsProd($pdo, 'products', 'compare_price_idr');
$hasComparePriceUsd = columnExistsProd($pdo, 'products', 'compare_price_usd');
$hasPriceUsd        = columnExistsProd($pdo, 'products', 'price_usd');
$hasColorColumn     = columnExistsProd($pdo, 'products', 'color');
$hasCategorySize    = columnExistsProd($pdo, 'categories', 'has_size');
// Cek kolom size_chart_image agar aman jika migrasi belum dijalankan
$hasSizeChart       = columnExistsProd($pdo, 'products', 'size_chart_image');

// FIX: Deteksi juga kolom flash-sale discount (sama seperti index.php & shop.php),
// sebelumnya tidak pernah di-select di sini sehingga diskon persen tidak pernah kebawa ke product.php
$hasDiscountPercent = columnExistsProd($pdo, 'products', 'discount_percent');
$hasDiscountStart   = columnExistsProd($pdo, 'products', 'discount_start_at');
$hasDiscountEnd     = columnExistsProd($pdo, 'products', 'discount_end_at');
$hasDiscountActive  = columnExistsProd($pdo, 'products', 'is_discount_active');

// Deteksi juga kolom price_usd & compare_price_usd (sama seperti index.php)
$priceUsdSelect     = $hasPriceUsd        ? 'p.price_usd,'              : 'NULL AS price_usd,';
$compareUsdSelect   = $hasComparePriceUsd ? 'p.compare_price_usd,'      : 'NULL AS compare_price_usd,';
$compareSelect      = $hasComparePriceIdr ? 'p.compare_price_idr,'      : 'NULL AS compare_price_idr,';
$colorSelect        = $hasColorColumn     ? 'p.color,'                  : 'NULL AS color,';
$catSizeSelect      = $hasCategorySize    ? 'c.has_size AS category_has_size' : '0 AS category_has_size';
$sizeChartSelect    = $hasSizeChart       ? 'p.size_chart_image,'       : 'NULL AS size_chart_image,';
$discountPercentSelect = $hasDiscountPercent ? 'p.discount_percent,'    : 'NULL AS discount_percent,';
$discountStartSelect   = $hasDiscountStart   ? 'p.discount_start_at,'   : 'NULL AS discount_start_at,';
$discountEndSelect     = $hasDiscountEnd     ? 'p.discount_end_at,'     : 'NULL AS discount_end_at,';
$discountActiveSelect  = $hasDiscountActive  ? 'p.is_discount_active,'  : '0 AS is_discount_active,';

// UPDATE: Ditambahkan p.composition, p.care, dan size_chart_image
$productStmt = $pdo->prepare(
    "SELECT p.id, p.category_id, p.name, p.slug, {$colorSelect} p.description, p.composition, p.care, p.thumbnail, {$sizeChartSelect}
            p.price_idr, {$priceUsdSelect} {$compareSelect} {$compareUsdSelect}
            {$discountPercentSelect} {$discountStartSelect} {$discountEndSelect} {$discountActiveSelect} p.is_active,
            c.name AS category_name, c.slug AS category_slug, {$catSizeSelect}
     FROM products p
     LEFT JOIN categories c ON c.id = p.category_id
     WHERE p.slug = :slug AND p.is_active = 1
     LIMIT 1"
);
$productStmt->execute(['slug' => $slug]);
$product = $productStmt->fetch(PDO::FETCH_ASSOC);

if (!$product) { http_response_code(404); exit('Product not found.'); }


$categoryName = $product['category_name'] ?: 'Product';
$categorySlug = strtolower((string)($product['category_slug'] ?: ''));

if ($hasCategorySize) {
    $hasSizeSelector = (int)$product['category_has_size'] === 1;
} else {
    $hasSizeSelector = $categorySlug === 'fashion';
}

/* ── gallery images ──────────────────────────────────── */
$imageStmt = $pdo->prepare(
    'SELECT image_path FROM product_images
     WHERE product_id = :product_id
     ORDER BY sort_order ASC, id ASC'
);
$imageStmt->execute(['product_id' => $product['id']]);
$detailImages = $imageStmt->fetchAll(PDO::FETCH_COLUMN);

$galleryImages = [];
if (!empty($product['thumbnail'])) $galleryImages[] = $product['thumbnail'];
foreach ($detailImages as $p) {
    if ($p !== '' && !in_array($p, $galleryImages, true)) $galleryImages[] = $p;
}
if (empty($galleryImages)) $galleryImages[] = 'assets/images/placeholder.png';

/* ── sizes ───────────────────────────────────────────── */
$sizeStmt = $pdo->prepare(
    'SELECT ps.id AS product_size_id, s.name, s.sort_order, ps.stock, ps.is_active
     FROM product_sizes ps INNER JOIN sizes s ON s.id=ps.size_id
     WHERE ps.product_id=:pid ORDER BY s.sort_order ASC, s.name ASC'
);
$sizeStmt->execute(['pid' => $product['id']]);
$productSizes = $sizeStmt->fetchAll(PDO::FETCH_ASSOC);

// Sort natural (1, 2, 10) di level PHP, supaya konsisten sebelum dikirim ke frontend.
usort($productSizes, function ($a, $b) {
    $nameCmp = strnatcasecmp((string)$a['name'], (string)$b['name']);
    if ($nameCmp !== 0) return $nameCmp;
    return ((int)($a['sort_order'] ?? 0)) <=> ((int)($b['sort_order'] ?? 0));
});

$availableSizes = array_values(array_filter($productSizes, fn($s) => (int)$s['is_active']===1 && (int)$s['stock']>0));
$isSoldOut = count($availableSizes) === 0;
$selectedSize = $isSoldOut ? '' : $availableSizes[0]['name'];
$selectedProductSizeId = $isSoldOut ? null : (int)$availableSizes[0]['product_size_id'];

/* ── categories ──────────────────────────────────────── */
$categories = [];
try {
    if (tableExistsProd($pdo, 'categories')) {
        $catStmt = $pdo->query("SELECT name, slug FROM categories ORDER BY id ASC");
        $categories = $catStmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {}

/* ── pricing (mendukung IDR & USD seperti index.php) ── */
function getBasePriceProd(array $product, string $currency = 'IDR'): float
{
    return $currency === 'USD'
        ? (float)($product['price_usd'] ?? 0)
        : (float)($product['price_idr'] ?? 0);
}

function getComparePriceProd(array $product, string $currency = 'IDR'): float
{
    if ($currency === 'USD') {
        return (float)($product['compare_price_usd'] ?? 0);
    }
    return (float)($product['compare_price_idr'] ?? 0);
}

function isDiscountCurrentlyActiveProd(array $product): bool
{
    if ((int)($product['is_discount_active'] ?? 0) !== 1) return false;
    if ((float)($product['discount_percent'] ?? 0) <= 0)  return false;
    $now = time();
    if (!empty($product['discount_start_at'])) { $s = strtotime((string)$product['discount_start_at']); if ($s !== false && $now < $s) return false; }
    if (!empty($product['discount_end_at']))   { $e = strtotime((string)$product['discount_end_at']);   if ($e !== false && $now > $e) return false; }
    return true;
}

function getFinalPriceProd(array $product, string $currency = 'IDR'): float
{
    $base = getBasePriceProd($product, $currency);
    if (!isDiscountCurrentlyActiveProd($product)) return $base;
    return max($base - ($base * ((float)($product['discount_percent'] ?? 0) / 100)), 0);
}

$originalPrice = getBasePriceProd($product, $currentCurrency);
$basePrice     = getFinalPriceProd($product, $currentCurrency);
$comparePrice  = getComparePriceProd($product, $currentCurrency);

$isFlashSaleActive = isDiscountCurrentlyActiveProd($product);
$hasDiscount        = $isFlashSaleActive || ($comparePrice > 0 && $comparePrice > $basePrice);
$comparePriceToShow = $isFlashSaleActive ? $originalPrice : $comparePrice;

$displayPrice        = formatCurrency($basePrice, $currentCurrency);
$displayComparePrice = $hasDiscount ? formatCurrency($comparePriceToShow, $currentCurrency) : null;

$hasColor = $hasColorColumn && trim((string)($product['color'] ?? '')) !== '';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <link rel="icon" type="image/png" href="<?= htmlspecialchars($brandLogo) ?>">
  <title><?= htmlspecialchars($product['name']) ?> — <?= htmlspecialchars($brandName) ?></title>
  <style>
@import url('https://fonts.googleapis.com/css2?family=JetBrains+Mono:ital,wght@0,100..800;1,100..800&display=swap');
/* ── reset (from index.php) ──────────────────────────── */
*{margin:0;padding:0;box-sizing:border-box}
html{scroll-behavior:smooth}
body{background:#fff;color:#111;font-family:'JetBrains Mono',monospace;text-transform:uppercase;animation:pageFadeIn .4s ease forwards;letter-spacing:.04em}
body.lock-scroll{overflow:hidden}
a{color:inherit;text-decoration:none}
img{display:block;width:100%}
button,input{font:inherit}
button{cursor:pointer}

/* ── NAVBAR (from index.php) ─────────────────────────── */
.navbar{width:100%;height:44px;background:#fff;display:flex;align-items:center;justify-content:space-between;padding:0 28px;position:sticky;top:0;z-index:60;border-bottom:1px solid #f0f0f0;}
.nav-left{display:flex;align-items:center;gap:0}
.brand-mark img { height: 32px; width: auto; display: block; border-radius: 50%; }
.nav-center{position:absolute;left:50%;transform:translateX(-50%);display:flex;align-items:center}
.nav-right{display:flex;align-items:center;gap:28px;margin-left:auto}
.brand-mark{font-size:22px;font-weight:300;letter-spacing:.08em;color:#111;line-height:1}
.menu-icon-wrap{width:28px;height:12px;display:flex;flex-direction:column;justify-content:center;gap:5px;cursor:pointer;background:none;border:none}
.menu-icon-wrap span{display:block;height:1px;background:#111;width:100%}
.nav-btn{background:none;border:none;font-size:10px;letter-spacing:.12em;color:#111;cursor:pointer;text-transform:uppercase}
.search-form{display:flex;align-items:center;gap:4px}
.search-form input{background:transparent;border:none;outline:none;color:#111;width:80px;font-size:10px;text-transform:uppercase;letter-spacing:.08em}
.search-form input::placeholder{color:#aaa}
.search-form button{background:transparent;border:none;color:#111;font-size:12px;line-height:1;padding:0}

/* ── OVERLAY + MENU (from index.php) ─────────────────── */
.overlay{position:fixed;inset:0;background:rgba(0,0,0,.15);opacity:0;visibility:hidden;transition:opacity .2s,visibility .2s;z-index:70}
.overlay.active{opacity:1;visibility:visible}
.menu-panel{position:fixed;top:0;left:0;width:300px;height:100vh;height:100dvh;background:#fff;transform:translateX(-100%);transition:transform .25s ease;z-index:80;display:flex;flex-direction:column}
.menu-panel.active{transform:translateX(0)}
.menu-head{height:44px;display:flex;align-items:center;justify-content:flex-end;padding:0 28px;flex-shrink:0}
.menu-close{background:none;border:none;font-size:24px;color:#111;line-height:1;font-weight:300;cursor:pointer}
.menu-body{display:flex;flex-direction:column;flex:1;padding:0 28px 40px;overflow-y:auto}

.menu-search-form{display:flex;align-items:center;border-bottom:1px solid #111;padding-bottom:8px;margin-bottom:32px;margin-top:10px}
.menu-search-form input{width:100%;border:none;outline:none;font-size:11px;text-transform:uppercase;letter-spacing:.08em;background:transparent;color:#111}
.menu-search-form input::placeholder{color:#aaa}
.menu-search-form button{background:transparent;border:none;font-size:16px;color:#111;cursor:pointer;padding:0 0 0 10px;line-height:1}

.menu-nav-primary{display:flex;flex-direction:column;gap:20px;margin-bottom:40px}
.menu-nav-primary a{font-size:10px;letter-spacing:.1em;color:#111;transition:opacity .15s}
.menu-nav-primary a:hover{opacity:.4}

/* Dropdown */
.dropdown-toggle { background: none; border: none; font-size: 10px; letter-spacing: .1em; color: #111; text-transform: uppercase; cursor: pointer; display: flex; align-items: center; justify-content: space-between; width: 100%; text-align: left; font-family: inherit; padding: 0; transition: opacity .15s; }
.dropdown-toggle:hover { opacity: .4; }
.dropdown-toggle::after { content: '+'; font-size: 10px; font-weight: 300; transition: transform 0.25s ease; }
.dropdown.open .dropdown-toggle::after { transform: rotate(45deg); }
.dropdown-menu { display: none; flex-direction: column; gap: 16px; padding-left: 12px; margin-top: 16px; border-left: 1px solid #eee; margin-left: 4px; }
.dropdown.open .dropdown-menu { display: flex; animation: pageFadeIn .3s ease forwards; }

.menu-nav-secondary{display:flex;flex-direction:column;gap:16px;margin-top:auto;padding-top:20px}
.menu-nav-secondary a{font-size:10px;letter-spacing:.1em;color:#888;transition:color .15s}
.menu-nav-secondary a:hover{color:#111}

/* ── CART SIDEBAR (from index.php) ───────────────────── */
.cart-panel{position:fixed;top:0;right:0;width:360px;max-width:100%;height:100vh;height:100dvh;background:#fff;transform:translateX(100%);transition:transform .25s ease;z-index:80;display:flex;flex-direction:column}
.cart-panel.active{transform:translateX(0)}
.cart-head{height:44px;display:flex;align-items:center;justify-content:space-between;padding:0 28px;flex-shrink:0;border-bottom:1px solid #f0f0f0}
.cart-title{font-size:10px;letter-spacing:.12em}
.cart-body{flex:1;overflow-y:auto;padding:24px 28px; padding-bottom: 30px;}
.cart-empty{display:flex;flex-direction:column;align-items:center;justify-content:center;height:100%;gap:10px;color:#bbb;font-size:10px;letter-spacing:.08em}
.cart-item{display:grid;grid-template-columns:60px 1fr auto;gap:16px;align-items:center;padding:16px 0;border-bottom:1px solid #f0f0f0}
.cart-item:last-child{border-bottom:none}
.cart-item-img{width:60px;height:76px;object-fit:cover;background:#f4f4f2}
.cart-item-name{font-size:10px;letter-spacing:.06em;margin-bottom:6px;line-height:1.4}
.cart-item-price{font-size:10px;color:#888;letter-spacing:.04em}
.cart-item-qty{display:flex;align-items:center;gap:10px;margin-top:8px}
.cart-item-qty button{width:18px;height:18px;border:1px solid #ddd;background:transparent;font-size:11px;display:flex;align-items:center;justify-content:center}
.cart-item-qty span{font-size:10px;min-width:14px;text-align:center}
.cart-item-remove{background:transparent;border:none;color:#ccc;font-size:14px;cursor:pointer;padding:2px;align-self:flex-start}
.cart-item-remove:hover{color:#111}
.cart-foot{padding:20px 28px 30px;border-top:1px solid #f0f0f0;flex-shrink:0;background:#fff;z-index:10;}
.cart-total{display:flex;justify-content:space-between;align-items:baseline;font-size:10px;margin-bottom:16px;letter-spacing:.08em}
.cart-total strong{font-size:12px;letter-spacing:.06em}
.cart-checkout-btn{display:block;width:100%;min-height:44px;background:#111;color:#fff;border:none;font-size:10px;letter-spacing:.14em;cursor:pointer}
.cart-checkout-btn:hover{background:#000}
.cart-checkout-btn:disabled{background:#ddd;cursor:not-allowed}

/* ── ACCOUNT MODAL (from index.php) ──────────────────── */
.account-popup,.info-popup{position:fixed;inset:0;z-index:100;display:flex;align-items:center;justify-content:center;padding:20px;pointer-events:none}
.account-popup.active,.info-popup.active{pointer-events:auto}
.account-popup__backdrop,.info-popup__backdrop{position:absolute;inset:0;background:rgba(0,0,0,.2);opacity:0;transition:opacity .2s}
.account-popup.active .account-popup__backdrop,.info-popup.active .info-popup__backdrop{opacity:1}
.account-popup__dialog,.info-popup__dialog{position:relative;width:100%;max-width:380px;background:#fff;padding:40px 36px;opacity:0;transform:translateY(12px);transition:opacity .2s,transform .2s}
.info-popup__dialog { max-width: 440px; }
.account-popup.active .account-popup__dialog,.info-popup.active .info-popup__dialog{opacity:1;transform:translateY(0)}
.account-popup__eyebrow{margin-bottom:6px;font-size:9px;letter-spacing:.18em;color:#aaa;text-align:center}
.account-popup__title,.info-popup__dialog h2{margin:0 0 28px;font-size:14px;font-weight:400;letter-spacing:.14em;text-align:center}
.account-tabs{display:flex;border-bottom:1px solid #eee;margin-bottom:24px}
.account-tab{flex:1;padding:10px;font-size:10px;letter-spacing:.1em;background:transparent;border:none;cursor:pointer;border-bottom:1px solid transparent;transition:border-color .15s,color .15s;color:#bbb}
.account-tab.active{border-bottom-color:#111;color:#111}
.account-form{display:flex;flex-direction:column;gap:10px}
.account-form input{width:100%;min-height:40px;padding:0 12px;border:1px solid #e8e8e8;background:#fff;font-size:11px;letter-spacing:.04em;outline:none;transition:border-color .15s;text-transform:none}
.account-form input:focus{border-color:#111}
.account-form input::placeholder{text-transform:uppercase;letter-spacing:.08em;font-size:10px;color:#ccc}
.account-submit{min-height:44px;background:#111;color:#fff;border:none;font-size:10px;letter-spacing:.14em;cursor:pointer;margin-top:4px}
.account-submit:hover{background:#000}
.account-msg{font-size:10px;text-align:center;padding:8px;text-transform:none;letter-spacing:.04em}
.account-msg.success{background:#f0f7f0;color:#2e7d32}
.account-msg.error{background:#fdf0f0;color:#c62828}
.popup-close{position:absolute;top:14px;right:14px;width:32px;height:32px;border:0;background:transparent;color:#111;font-size:20px;font-weight:300;line-height:1}

.info-popup__content{overflow-y:auto;max-height:calc(85vh - 120px);padding-right:8px;color:#555;text-transform:none}
.info-section{margin-bottom:20px}
.info-section h3{font-size:10px;letter-spacing:.14em;text-transform:uppercase;color:#111;margin-bottom:8px}
.info-section p{font-size:12px;line-height:1.8;text-transform:none;letter-spacing:.02em}

/* ── TOAST ───────────────────────────────────────────── */
.toast-container{position:fixed;bottom:24px;right:24px;z-index:200;display:flex;flex-direction:column;gap:6px;pointer-events:none}
.toast{background:#111;color:#fff;padding:10px 16px;font-size:10px;letter-spacing:.1em;opacity:0;transform:translateY(8px);transition:opacity .2s,transform .2s;pointer-events:none;max-width:260px}
.toast.show{opacity:1;transform:translateY(0)}

/* ── SIZE CHART MODAL ────────────────────────────────── */
.size-chart-modal { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0, 0, 0, 0.7); z-index: 999; display: flex; align-items: center; justify-content: center; opacity: 0; visibility: hidden; transition: opacity 0.3s ease; }
.size-chart-modal.active { opacity: 1; visibility: visible; }
.size-chart-content { position: relative; max-width: 90%; max-height: 90vh; background: #fff; padding: 20px; border-radius: 8px; text-align: center; }
.size-chart-content img { max-width: 100%; max-height: 80vh; object-fit: contain; }
.close-size-chart { position: absolute; top: -15px; right: -15px; background: #111; color: #fff; border: none; border-radius: 50%; width: 30px; height: 30px; cursor: pointer; font-size: 16px; font-weight: bold; display: flex; align-items: center; justify-content: center;}

/* ── FOOTER (from index.php) ─────────────────────────── */
.footer{padding:28px;border-top:1px solid #f0f0f0}
.footer-bottom{display:flex;justify-content:center;align-items:center;gap:12px;flex-wrap:wrap}
.footer-copy{font-size:9px;color:#bbb;letter-spacing:.08em;text-transform:none;text-align:center;}

/* ── FOOTER SECONDARY NAV ───────────────────────────────────── */
.footer-secondary {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 16px;
  padding: 24px 28px;
  border-top: 1px solid #f0f0f0;
  font-size: 10px;
  letter-spacing: .1em;
}

.footer-secondary-left,
.footer-secondary-right {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 16px;
}

.footer-secondary a {
  color: #111;
  transition: opacity .15s;
}

.footer-secondary a:hover {
  opacity: 0.6;
}

/* ════════════════════════════════════════════════════
   PRODUCT SHELL & NEW LAYOUT STYLES (Gallery Horizontal Slider)
═════════════════════════════════════════════════════ */
.product-restyle {
    background: #fff;
    width: 100%;
}

/* TOP: Visual Gallery Slider (3 foto per baris untuk Desktop) */
.gallery-restyle {
    display: flex;
    overflow-x: auto;
    scroll-snap-type: x mandatory;
    gap: 4px;
    background: #fff; /* Background putih polos */
    width: 100%;
    margin-bottom: 20px;
    scrollbar-width: none;
}
.gallery-restyle::-webkit-scrollbar {
    display: none;
}
.gallery-restyle .gallery-slide {
    flex: 0 0 calc(33.3333% - 2.67px); 
    scroll-snap-align: start;
    position: relative;
    aspect-ratio: 4 / 3;
    overflow: hidden;
    background: #fff; /* Background putih polos */
    display: flex;
    align-items: center;
    justify-content: center;
}
.gallery-restyle .gallery-slide img {
    width: 100%;
    height: 100%;
    object-fit: contain; /* Memastikan foto tidak kepotong sama sekali */
    background: #fff; /* Background putih polos */
    display: block;
    user-select: none;
    -webkit-user-drag: none;
}

/* MIDDLE: Action Bar */
.action-bar-restyle {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 15px 40px;
    font-family: 'JetBrains Mono', monospace;
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    background: #fff;
}
.action-left {
    display: flex;
    align-items: center;
    gap: 40px;
}
.product-name {
    font-size: 11px;
    font-weight: bold;
    letter-spacing: 0.1em;
    margin: 0;
}
.product-price-wrapper {
    color: #555;
    display: flex;
    gap: 10px;
}
.price-compare {
    text-decoration: line-through;
    opacity: 0.6;
}
.action-right {
    display: flex;
    align-items: center;
    gap: 30px;
}
.color-info {
    display: flex;
    align-items: center;
    gap: 8px;
    color: #333;
}
.color-swatch {
    width: 24px;
    height: 12px;
    background: #111; 
    display: inline-block;
}
.size-selector {
    display: flex;
    align-items: center;
    gap: 15px;
}
.size-label {
    color: #111;
}
.size-btn-group {
    display: flex;
    gap: 15px;
}
.size-btn {
    background: none;
    border: none;
    font-family: inherit;
    font-size: 10px;
    text-transform: uppercase;
    cursor: pointer;
    padding: 2px 0;
    border-bottom: 1px solid transparent;
    transition: border 0.2s;
    color: #555;
}
.size-btn:hover:not(:disabled) {
    color: #111;
}
.size-btn.active {
    border-bottom-color: #111;
    color: #111;
}
.size-btn:disabled {
    color: #ccc;
    cursor: not-allowed;
    text-decoration: line-through;
}
.btn-add-cart {
    background: #2b2b29;
    color: #fff;
    border: none;
    padding: 12px 40px;
    font-family: inherit;
    font-size: 10px;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    cursor: pointer;
    transition: background 0.2s;
    min-height: 38px;
}
.btn-add-cart:hover:not(:disabled) {
    background: #000;
}
.btn-add-cart:disabled {
    background: #999;
    cursor: not-allowed;
}

/* BOTTOM: Details Area */
.details-restyle {
    padding: 20px 40px 60px;
    width: 40%;
    min-width: 320px;
    font-family: 'JetBrains Mono', monospace;
    font-size: 11px;
    line-height: 1.6;
    color: #333;
    text-transform: none;
    letter-spacing: 0.02em;
}
.details-desc {
    margin-bottom: 25px;
}
.details-desc p {
    margin-bottom: 12px;
}
.details-links {
    display: flex;
    flex-direction: column;
    gap: 6px;
}
.detail-row {
    display: flex;
    align-items: baseline;
    gap: 15px;
}
.detail-label {
    color: #111;
    width: 130px;
    flex-shrink: 0;
    font-weight: normal;
}
.detail-val {
    color: #777;
}
.btn-text-link {
    background: none;
    border: none;
    color: #777;
    cursor: pointer;
    font-family: inherit;
    font-size: inherit;
    padding: 0;
    text-align: left;
}
.btn-text-link:hover, .details-links a:hover {
    color: #111;
}
.details-links a {
    color: #777;
}

/* ── RESPONSIVE ──────────────────────────────────────── */
@media(max-width:1024px){
    .gallery-restyle .gallery-slide { flex: 0 0 calc(33.3333% - 2.67px); } /* Tetap 3 item per view */
    .action-bar-restyle { padding: 15px 20px; flex-wrap: wrap; gap: 20px; }
    .action-right { flex-wrap: wrap; gap: 20px; }
    .details-restyle { padding: 20px; width: 60%; }
}

@media(max-width:768px){
  .navbar{padding:0 18px}
  .nav-right .search-form,
  .nav-right #openAccountBtn { display: none; }
  .account-popup__dialog, .info-popup__dialog{padding:32px 20px}
  .toast-container{right:12px;bottom:12px;left:12px}
  .toast{max-width:100%}
  .footer-bottom{flex-direction:column;align-items:center;text-align:center;gap:10px}

  /* Gallery Mobile: 1 foto per slide (swipe horizontal) */
  .gallery-restyle {
      display: flex;
      overflow-x: auto;
      scroll-snap-type: x mandatory;
      -webkit-overflow-scrolling: touch;
      scrollbar-width: none;
  }
  .gallery-restyle::-webkit-scrollbar { display: none; }
  .gallery-restyle .gallery-slide {
      flex: 0 0 100%;
      width: 100%;
      scroll-snap-align: start;
  }

  .action-bar-restyle {
      flex-direction: column;
      align-items: flex-start;
  }
  .action-left { justify-content: space-between; width: 100%; margin-bottom: 10px; }
  .action-right { justify-content: space-between; width: 100%; }
  .btn-add-cart { width: 100%; margin-top: 15px; }
  .details-restyle { width: 100%; }
}

/* ── MEDIA QUERIES FOR ACCOUNT BUTTON (Added from index.php) ── */
@media(min-width:561px){
  #openAccountBtnMobile{display:none}
}
@media(max-width:560px){
  #openAccountBtnMobile{display:block; text-align:left; width:100%; box-sizing:border-box;}
}

/* ── ANIMATIONS ──────────────────────────────────────── */
@keyframes pageFadeIn{from{opacity:0}to{opacity:1}}
  </style>
</head>
<body>
  <?php if (file_exists(__DIR__ . '/loader.php')) include_once 'loader.php'; ?>
  <div class="overlay" id="overlay"></div>
  <div class="toast-container" id="toastContainer" aria-live="polite"></div>

  <aside class="menu-panel" id="menuPanel" aria-label="Main menu">
    <div class="menu-head">
      <button class="menu-close" id="closeMenu" aria-label="Close menu">×</button>
    </div>
    <div class="menu-body">
      <form class="menu-search-form" action="index.php" method="GET" role="search">
        <?php if ($category !== ''): ?>
          <input type="hidden" name="category" value="<?= htmlspecialchars($category) ?>">
        <?php endif; ?>
        <input type="text" name="search" placeholder="SEARCH" aria-label="Search products">
        <button type="submit" aria-label="Search">&#8594;</button>
      </form>
      <nav class="menu-nav-primary">
        <div class="dropdown" id="shopDropdown">
          <button class="dropdown-toggle" id="shopDropdownBtn" aria-expanded="false">Shop</button>
          <div class="dropdown-menu" id="shopDropdownMenu">
            <a href="shop.php">All</a>
            <?php foreach ($categories as $cat): ?>
              <a href="index.php?category=<?= urlencode((string)$cat['slug']) ?>"><?= htmlspecialchars((string)$cat['name']) ?></a>
            <?php endforeach; ?>
          </div>
        </div>
        <a href="lookbook.php">LookBook</a>
        <a href="about.php">About</a>
        <a href="research.php">Further Research</a>
        <button class="nav-btn" id="openAccountBtnMobile" aria-label="Account">Account</button>

<div class="dropdown" id="currencyDropdown">
  <button class="dropdown-toggle" id="currencyDropdownBtn" aria-expanded="false">Currency (<?= $currentCurrency ?>)</button>
  <div class="dropdown-menu">
    <a href="product.php?slug=<?= urlencode($slug) ?><?= $search !== '' ? '&search='.urlencode($search) : '' ?><?= $category !== '' ? '&category='.urlencode($category) : '' ?>&currency=IDR">IDR</a>
    <a href="product.php?slug=<?= urlencode($slug) ?><?= $search !== '' ? '&search='.urlencode($search) : '' ?><?= $category !== '' ? '&category='.urlencode($category) : '' ?>&currency=USD">USD</a>
  </div>
</div>
   
  </aside>

  <aside class="cart-panel" id="cartPanel" aria-label="Shopping cart">
    <div class="cart-head">
      <div class="cart-title">Cart (<span id="cartCount">0</span>)</div>
      <button class="nav-btn" id="closeCart" aria-label="Close cart">×</button>
    </div>
    <div class="cart-body" id="cartBody">
      <div class="cart-empty"><span>Your cart is empty</span></div>
    </div>
    <div class="cart-foot" id="cartFoot" style="display:none">
      <div class="cart-total">
        <span>Total</span>
        <strong id="cartTotal">RP 0</strong>
      </div>
      <button class="cart-checkout-btn" id="checkoutBtn">Proceed to Checkout</button>
    </div>
  </aside>

  <div id="accountPopup" class="account-popup" role="dialog" aria-modal="true" aria-labelledby="accountPopupTitle">
    <div class="account-popup__backdrop" id="accountBackdrop"></div>
    <div class="account-popup__dialog">
      <button type="button" class="popup-close" id="closeAccountBtn" aria-label="Close">×</button>
      <div class="account-popup__eyebrow"><?= htmlspecialchars($brandName) ?></div>
      <h2 class="account-popup__title" id="accountPopupTitle">My Account</h2>
      <div class="account-tabs">
        <button class="account-tab active" data-tab="login" aria-selected="true">Sign In</button>
        <button class="account-tab" data-tab="register" aria-selected="false">Register</button>
      </div>
      <div id="tabLogin">
        <div id="loginMsg" class="account-msg" style="display:none"></div>
        <div class="account-form">
          <input type="email" id="loginEmail" placeholder="Email" autocomplete="email">
          <input type="password" id="loginPassword" placeholder="Password" autocomplete="current-password">
          <button class="account-submit" id="loginBtn">Sign In</button>
        </div>
      </div>
      <div id="tabRegister" style="display:none">
        <div id="registerMsg" class="account-msg" style="display:none"></div>
        <div class="account-form">
          <input type="text" id="regName" placeholder="Full Name" autocomplete="name">
          <input type="email" id="regEmail" placeholder="Email" autocomplete="email">
          <input type="password" id="regPassword" placeholder="Password" autocomplete="new-password">
          <button class="account-submit" id="registerBtn">Create Account</button>
        </div>
      </div>
    </div>
  </div>

  <div id="termsPopup" class="info-popup" role="dialog" aria-modal="true" aria-label="Terms and Conditions">
    <div class="info-popup__backdrop" id="termsBackdrop"></div>
    <div class="info-popup__dialog">
      <button class="popup-close" id="closeTermsBtn" aria-label="Close">×</button>
      <h2>Terms &amp; Conditions</h2>
      <div class="info-popup__content">
        <div class="info-section"><h3>General</h3><p>This website is operated by Pastpresentfurther. By visiting our site and/or purchasing from us, you agree to be bound by the following Terms and Conditions.</p></div>
        <div class="info-section"><h3>Payments and Charges</h3><p>We currently accept payments via Bank Transfer and other payment methods displayed at checkout. Shipping costs are calculated based on your order total, delivery location, and selected shipping method.</p></div>
        <div class="info-section"><h3>Shipping Information</h3><p>Orders will be prepared for shipment within 1–2 working days after payment confirmation, unless otherwise stated.</p></div>
        <div class="info-section"><h3>Exchange &amp; Return Policy</h3><p>All sales are final, unless the item received is defective or incorrect. Requests must be submitted within 3 days of receiving the order.</p></div>
      </div>
    </div>
  </div>

  <div id="faqPopup" class="info-popup" role="dialog" aria-modal="true" aria-label="FAQ">
    <div class="info-popup__backdrop" id="faqBackdrop"></div>
    <div class="info-popup__dialog">
      <button class="popup-close" id="closeFaqBtn" aria-label="Close">×</button>
      <h2>FAQ</h2>
      <div class="info-popup__content">
        <div class="info-section"><h3>Do I need an account to place an order?</h3><p>Creating an account is not mandatory. Registering allows you to track orders, view order history, and receive release updates.</p></div>
        <div class="info-section"><h3>How do I place an order?</h3><p>Select your desired product, choose the available option, and proceed to checkout.</p></div>
        <div class="info-section"><h3>How can I check my order status?</h3><p>After payment verification, you will receive order and shipping updates through email.</p></div>
        <div class="info-section"><h3>Do you accept returns or exchanges?</h3><p>All sales are final unless the received item is defective or incorrect.</p></div>
      </div>
    </div>
  </div>

  <header class="navbar">
    <div class="nav-left">
      <button class="menu-icon-wrap" id="menuToggle" aria-label="Open menu">
        <span></span>
        <span></span>
        <span></span>
      </button>
    </div>
    <div class="nav-center">
      <a href="index.php" class="brand-mark">
        <img src="<?= htmlspecialchars($brandLogo) ?>" alt="<?= htmlspecialchars($brandName) ?>">
      </a>
    </div>
    <div class="nav-right">
      <form class="search-form" action="index.php" method="GET" role="search">
        <input type="text" name="search" placeholder="Search" aria-label="Search products">
        <button type="submit" aria-label="Search">&#8981;</button>
      </form>
      <button class="nav-btn" id="openAccountBtn" aria-label="Account">Account</button>
      <button class="nav-btn" id="openCartBtn" aria-label="Cart">Cart <span id="navCartCount">0</span></button>
    </div>
  </header>

  <main class="product-restyle">

    <!-- Visual Top Section -->
    <section class="gallery-restyle" id="productGallery" aria-label="Product gallery">
        <?php foreach ($galleryImages as $i => $imagePath): ?>
          <a class="gallery-slide" href="<?= htmlspecialchars($imagePath) ?>" target="_blank" rel="noopener">
            <img src="<?= htmlspecialchars($imagePath) ?>" alt="<?= htmlspecialchars($product['name']) ?>" loading="lazy" data-index="<?= $i ?>">
          </a>
        <?php endforeach; ?>
    </section>

    <!-- Middle Action Bar Section -->
    <div class="action-bar-restyle">
        <div class="action-left">
            <h1 class="product-name"><?= htmlspecialchars($product['name']) ?></h1>
            <div class="product-price-wrapper">
                <?php if ($hasDiscount): ?><span class="price-compare"><?= htmlspecialchars($displayComparePrice) ?></span><?php endif; ?>
                <span class="price-current"><?= htmlspecialchars($displayPrice) ?></span>
            </div>
        </div>
        
        <div class="action-right">
            <?php if ($hasColor): ?>
                <div class="color-info">
                    <span class="size-label">Color:</span> <?= htmlspecialchars((string)$product['color']) ?>
                    <span class="color-swatch"></span>
                </div>
            <?php endif; ?>

            <?php if ($hasSizeSelector && !$isSoldOut): ?>
                <div class="size-selector">
                    <span class="size-label">Size</span>
                    <div class="size-btn-group" id="sizeBtnGroup" role="group" aria-label="Select size">
                        <?php foreach ($availableSizes as $size): ?>
                            <?php $isSelectedOpt = $selectedProductSizeId === (int)$size['product_size_id']; ?>
                            <button
                                type="button"
                                class="size-btn <?= $isSelectedOpt ? 'active' : '' ?>"
                                data-id="<?= (int)$size['product_size_id'] ?>"
                                data-size="<?= htmlspecialchars($size['name']) ?>"
                                data-stock="<?= (int)$size['stock'] ?>"
                            ><?= htmlspecialchars($size['name']) ?></button>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php elseif ($isSoldOut): ?>
                <div class="size-selector"><span class="size-label">Sold Out</span></div>
            <?php endif; ?>

            <button type="button" class="btn-add-cart" id="addToCartBtn" <?= $isSoldOut ? 'disabled' : '' ?>>
                <span class="cart-btn__label"><?= $isSoldOut ? 'Sold Out' : 'Add to cart' ?></span>
            </button>
        </div>
    </div>

    <!-- Bottom Left Information Section -->
    <div class="details-restyle">
        <div class="details-desc">
            <p><?= nl2br(htmlspecialchars((string)$product['description'])) ?></p>
        </div>
        
        <div class="details-links">
            <?php if (!empty($product['composition']) || !empty($product['care'])): ?>
            <div class="detail-row">
                <span class="detail-label">Materials and Care</span>
                <span class="detail-val"><?= htmlspecialchars((string)$product['composition']) ?> <?= htmlspecialchars((string)$product['care']) ?></span>
            </div>
            <?php endif; ?>

            <?php if (!empty($product['size_chart_image'])): ?>
            <div class="detail-row">
                <span class="detail-label">Size Guide</span>
                <button type="button" class="btn-text-link" id="btn-size-chart">View guidelines</button>
            </div>
            <?php endif; ?>
            
            <div class="detail-row">
                <span class="detail-label">Shipping & Returns</span>
                <a href="shipping.php">Review Policy</a>
            </div>
        </div>
    </div>

  </main>

    <div class="footer-secondary">
    <div class="footer-secondary-left">
      <a href="contact.php">CONTACT</a>
      <a href="stockist.php">STOCKIST</a>
    </div>
    <div class="footer-secondary-right">
      <a href="shipping.php">SHIPPING &amp; RETURNS</a>
      <a href="legal.php">LEGAL</a>
    </div>
  </div>

  <!-- MODAL SIZE CHART -->
  <?php if (!empty($product['size_chart_image'])): ?>
  <div id="modal-size-chart" class="size-chart-modal" role="dialog" aria-modal="true">
      <div class="size-chart-content">
          <button class="close-size-chart" id="close-size-chart" aria-label="Close">&times;</button>
          <img src="<?= htmlspecialchars($product['size_chart_image']) ?>" alt="Size Chart <?= htmlspecialchars($product['name']) ?>">
      </div>
  </div>
  <?php endif; ?>

  <footer class="footer" aria-label="Site footer">
    <div class="footer-bottom">
      <span class="footer-copy">© 2025 PASTPRESENTFURTHER - VAT: 0607250040631 - S.L Village Klapanunggal Bogor West Java, 16871 • Development by Cantum Studio</span>
    </div>
  </footer>

  <script>
  (function () {
    'use strict';

    const productId       = <?= (int)$product['id'] ?>;
    const hasSizeSelector = <?= $hasSizeSelector ? 'true' : 'false' ?>;
    const isSoldOut       = <?= $isSoldOut ? 'true' : 'false' ?>;

    // Sinkron dengan index.php: currency dari PHP → JS
    const CURRENT_CURRENCY = <?= json_encode($currentCurrency) ?>;

    // PHP variables for cart
    const prodName  = <?= json_encode($product['name']) ?>;
    const prodSlug  = <?= json_encode($product['slug']) ?>;
    const prodThumb = <?= json_encode($product['thumbnail']) ?>;
    const prodPrice = <?= json_encode((float)$basePrice) ?>;

    let selectedSize          = <?= json_encode($selectedSize) ?>;
    let selectedProductSizeId = <?= json_encode($selectedProductSizeId) ?>;
    let selectedStock         = <?= json_encode($selectedProductSizeId ? (int)($availableSizes[0]['stock'] ?? 0) : 0) ?>;
    const quantity            = 1;

    /* ── DOM refs ───────────────────────────────────── */
    const body         = document.body;
    const overlay      = document.getElementById('overlay');
    const menuPanel    = document.getElementById('menuPanel');
    const cartPanel    = document.getElementById('cartPanel');
    const accountPopup = document.getElementById('accountPopup');
    const termsPopup   = document.getElementById('termsPopup');
    const faqPopup     = document.getElementById('faqPopup');
    const addToCartBtn = document.getElementById('addToCartBtn');

    let cartItems = JSON.parse(localStorage.getItem('ppf_cart') || '[]');

    function showToast(msg) {
      const c = document.getElementById('toastContainer');
      const t = document.createElement('div');
      t.className = 'toast'; t.textContent = msg;
      c.appendChild(t);
      requestAnimationFrame(() => requestAnimationFrame(() => t.classList.add('show')));
      setTimeout(() => { t.classList.remove('show'); setTimeout(() => t.remove(), 300); }, 2600);
    }

    function anyOpen() {
      return menuPanel.classList.contains('active') ||
             cartPanel.classList.contains('active') ||
             accountPopup.classList.contains('active') ||
             termsPopup.classList.contains('active') ||
             faqPopup.classList.contains('active');
    }
    function setOverlay(on) {
      overlay.classList.toggle('active', on);
      body.classList.toggle('lock-scroll', on);
    }
    function closeAll()  {
      [menuPanel, cartPanel, accountPopup, termsPopup, faqPopup].forEach(el => el.classList.remove('active'));
    }
    function openMenu()    { closeAll(); menuPanel.classList.add('active');    setOverlay(true); }
    function openCart()    { closeAll(); cartPanel.classList.add('active');    setOverlay(true); }
    function openAccount() { closeAll(); accountPopup.classList.add('active'); setOverlay(true); }

    overlay.addEventListener('click', () => { closeAll(); setOverlay(false); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') { closeAll(); setOverlay(false); } });

    document.getElementById('menuToggle').addEventListener('click', openMenu);
    document.getElementById('closeMenu').addEventListener('click', () => { menuPanel.classList.remove('active'); if(!anyOpen()) setOverlay(false); });
    
    document.getElementById('openCartBtn').addEventListener('click', openCart);
    document.getElementById('closeCart').addEventListener('click', () => { cartPanel.classList.remove('active'); if(!anyOpen()) setOverlay(false); });

    document.getElementById('openAccountBtn').addEventListener('click', openAccount);

    const openAccountBtnMobile = document.getElementById('openAccountBtnMobile');
    if (openAccountBtnMobile) openAccountBtnMobile.addEventListener('click', e => { e.preventDefault(); openAccount(); });

    const menuOpenAccountBtn = document.getElementById('menuOpenAccountBtn');
    if (menuOpenAccountBtn) menuOpenAccountBtn.addEventListener('click', e => { e.preventDefault(); openAccount(); });

    const menuOpenCartBtn = document.getElementById('menuOpenCartBtn');
    if (menuOpenCartBtn) menuOpenCartBtn.addEventListener('click', e => { e.preventDefault(); openCart(); });

    document.getElementById('closeAccountBtn').addEventListener('click', () => { accountPopup.classList.remove('active'); if(!anyOpen()) setOverlay(false); });
    document.getElementById('accountBackdrop').addEventListener('click', () => { accountPopup.classList.remove('active'); if(!anyOpen()) setOverlay(false); });

    /* DROPDOWN TOGGLE LISTENER (semua dropdown, termasuk Currency) */
    document.querySelectorAll('.dropdown-toggle').forEach(btn => {
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        this.parentElement.classList.toggle('open');
        const expanded = this.getAttribute('aria-expanded') === 'true';
        this.setAttribute('aria-expanded', !expanded);
      });
    });

    document.querySelectorAll('.account-tab').forEach(tab => {
      tab.addEventListener('click', function () {
        document.querySelectorAll('.account-tab').forEach(t => { t.classList.remove('active'); t.setAttribute('aria-selected','false'); });
        this.classList.add('active'); this.setAttribute('aria-selected','true');
        const target = this.dataset.tab;
        document.getElementById('tabLogin').style.display    = target === 'login'    ? '' : 'none';
        document.getElementById('tabRegister').style.display = target === 'register' ? '' : 'none';
      });
    });

    document.getElementById('loginBtn').addEventListener('click', () => {
      const email = document.getElementById('loginEmail').value.trim();
      const pass  = document.getElementById('loginPassword').value;
      const msg   = document.getElementById('loginMsg');
      if (!email || !pass) { msg.className='account-msg error'; msg.textContent='Please fill in all fields.'; msg.style.display='block'; return; }
      msg.className='account-msg success'; msg.textContent='Redirecting...'; msg.style.display='block';
      setTimeout(() => { window.location.href = 'login.php?email=' + encodeURIComponent(email); }, 700);
    });
    document.getElementById('registerBtn').addEventListener('click', () => {
      const name  = document.getElementById('regName').value.trim();
      const email = document.getElementById('regEmail').value.trim();
      const pass  = document.getElementById('regPassword').value;
      const msg   = document.getElementById('registerMsg');
      if (!name || !email || !pass) { msg.className='account-msg error'; msg.textContent='Please fill in all fields.'; msg.style.display='block'; return; }
      msg.className='account-msg success'; msg.textContent='Redirecting...'; msg.style.display='block';
      setTimeout(() => { window.location.href = 'register.php?email=' + encodeURIComponent(email) + '&name=' + encodeURIComponent(name); }, 700);
    });

    function openModal(m) { closeAll(); m.classList.add('active'); setOverlay(true); }
    function closeModal(m){ m.classList.remove('active'); if(!anyOpen()) setOverlay(false); }

    ['openTermsLink','menuOpenTermsBtn'].forEach(id => {
      const el = document.getElementById(id); if (el) el.addEventListener('click', e => { e.preventDefault(); openModal(termsPopup); });
    });
    ['openFaqLink','menuOpenFaqBtn'].forEach(id => {
      const el = document.getElementById(id); if (el) el.addEventListener('click', e => { e.preventDefault(); openModal(faqPopup); });
    });
    document.getElementById('closeTermsBtn').addEventListener('click', () => closeModal(termsPopup));
    document.getElementById('termsBackdrop').addEventListener('click', () => closeModal(termsPopup));
    document.getElementById('closeFaqBtn').addEventListener('click',   () => closeModal(faqPopup));
    document.getElementById('faqBackdrop').addEventListener('click',   () => closeModal(faqPopup));

    /* ── size buttons ────── */
    document.querySelectorAll('.size-btn').forEach(btn => {
      btn.addEventListener('click', function () {
        if (this.disabled) return;
        document.querySelectorAll('.size-btn').forEach(b => b.classList.remove('active'));
        this.classList.add('active');
        selectedSize = this.dataset.size;
        selectedProductSizeId = this.dataset.id;
        selectedStock = parseInt(this.dataset.stock || '0', 10) || 0;
      });
    });

    function hasSelection() { return !hasSizeSelector || Boolean(selectedProductSizeId); }

    /* ── CART LOGIC (Synced with index.php LocalStorage) ──────────────────── */
    function saveCart() { localStorage.setItem('ppf_cart', JSON.stringify(cartItems)); }

    function formatCurrencyJS(amount) {
      const validAmount = parseFloat(amount) || 0;
      if (CURRENT_CURRENCY === 'USD') {
        return '$' + validAmount.toFixed(2);
      }
      return 'RP ' + Math.round(validAmount).toLocaleString('id-ID');
    }

    function renderCart() {
      const body  = document.getElementById('cartBody');
      const foot  = document.getElementById('cartFoot');
      const count = cartItems.reduce((s, i) => s + i.qty, 0);
      
      const total = cartItems.reduce((s, i) => s + (parseFloat(i.price) || 0) * i.qty, 0);

      document.getElementById('cartCount').textContent    = count;
      document.getElementById('navCartCount').textContent = count;

      const menuCartCountEl = document.getElementById('menuCartCount');
      if (menuCartCountEl) menuCartCountEl.textContent = count;

      if (cartItems.length === 0) {
        body.innerHTML = '<div class="cart-empty"><span>Your cart is empty</span></div>';
        foot.style.display = 'none';
        return;
      }

      foot.style.display = '';
      document.getElementById('cartTotal').textContent = formatCurrencyJS(total);

      body.innerHTML = cartItems.map((item, idx) => `
        <div class="cart-item">
          <img class="cart-item-img" src="${item.thumb}" alt="${item.name}">
          <div>
            <div class="cart-item-name">${item.name}</div>
            <div class="cart-item-price">${formatCurrencyJS(item.price)}</div>
            <div class="cart-item-qty">
              <button aria-label="Decrease" data-action="dec" data-idx="${idx}">−</button>
              <span>${item.qty}</span>
              <button aria-label="Increase" data-action="inc" data-idx="${idx}">+</button>
            </div>
          </div>
          <button class="cart-item-remove" aria-label="Remove" data-action="remove" data-idx="${idx}">×</button>
        </div>
      `).join('');

      body.querySelectorAll('[data-action]').forEach(btn => {
        btn.addEventListener('click', () => {
          const idx    = parseInt(btn.dataset.idx, 10);
          const action = btn.dataset.action;
          if (action === 'inc') {
            const stockLimit = parseInt(cartItems[idx].stock || '0', 10) || 0;
            if (stockLimit > 0 && cartItems[idx].qty >= stockLimit) {
              showToast('Out Of Stock ');
              return;
            }
            cartItems[idx].qty++;
          }
          else if (action === 'dec') { cartItems[idx].qty--; if (cartItems[idx].qty <= 0) cartItems.splice(idx, 1); }
          else if (action === 'remove') { cartItems.splice(idx, 1); }
          saveCart(); renderCart();
        });
      });
    }

    document.getElementById('checkoutBtn').addEventListener('click', async () => { 
      const btn = document.getElementById('checkoutBtn');
      const origText = btn.textContent;
      btn.disabled = true;
      btn.textContent = 'Preparing Checkout...';

      try {
        const fd = new FormData();
        fd.append('cart_data', JSON.stringify(cartItems));

        await fetch('sync-cart.php', { method: 'POST', body: fd });
        window.location.href = 'checkout.php';
      } catch (err) {
        showToast('Failed to prepare checkout.');
        btn.disabled = false;
        btn.textContent = origText;
      }
    });

    async function doAddToCart() {
      if (!hasSelection()) { showToast('Please select an available option first.'); return; }
      if (selectedStock <= 0) { showToast('Stok untuk ukuran ini habis.'); return; }

      const origText = addToCartBtn.querySelector('.cart-btn__label').textContent;
      addToCartBtn.disabled = true;
      addToCartBtn.querySelector('.cart-btn__label').textContent = 'Adding...';

      try {
        const fd = new FormData();
        fd.append('product_id', productId);
        fd.append('quantity', quantity);
        if (selectedProductSizeId) fd.append('product_size_id', selectedProductSizeId);
        await fetch('add-to-cart.php', { method: 'POST', body: fd, headers: {'X-Requested-With': 'XMLHttpRequest'} });
      } catch (err) { }

      const itemName = prodName + (selectedSize ? ` - ${selectedSize}` : '');
      const existingIdx = cartItems.findIndex(i => i.id === productId && i.name === itemName);

      if (existingIdx > -1) {
        if (cartItems[existingIdx].qty + quantity > selectedStock) {
          showToast('Stok tersisa hanya ' + selectedStock);
          addToCartBtn.disabled = false;
          addToCartBtn.querySelector('.cart-btn__label').textContent = origText;
          return;
        }
        cartItems[existingIdx].qty += quantity;
      } else {
        cartItems.push({
          id: productId,
          slug: prodSlug,
          size_id: selectedProductSizeId,
          name: itemName,
          thumb: prodThumb,
          price: prodPrice,
          qty: quantity,
          stock: selectedStock,
          currency: CURRENT_CURRENCY
        });
      }

      saveCart();
      renderCart();

      setTimeout(() => {
        if (!isSoldOut) addToCartBtn.disabled = false;
        addToCartBtn.querySelector('.cart-btn__label').textContent = origText;
        showToast('Added to cart ✓');
        openCart();
      }, 300);
    }

    if(addToCartBtn) {
        addToCartBtn.addEventListener('click', doAddToCart);
    }
    renderCart();

    /* ── SIZE CHART MODAL LOGIC ── */
    const btnSizeChart = document.getElementById('btn-size-chart');
    const modalSizeChart = document.getElementById('modal-size-chart');
    const closeSizeChart = document.getElementById('close-size-chart');

    if (btnSizeChart && modalSizeChart) {
        btnSizeChart.addEventListener('click', (e) => {
            e.preventDefault();
            modalSizeChart.classList.add('active');
        });

        closeSizeChart.addEventListener('click', () => {
            modalSizeChart.classList.remove('active');
        });

        modalSizeChart.addEventListener('click', (e) => {
            if (e.target === modalSizeChart) {
                modalSizeChart.classList.remove('active');
            }
        });
    }

  })();
  </script>
</body>
</html>
<?php
session_start();

// Tangkap pilihan currency dari URL
if (isset($_GET['currency']) && in_array(strtoupper($_GET['currency']), ['IDR', 'USD'])) {
    $_SESSION['currency'] = strtoupper($_GET['currency']);
}

// Default ke IDR jika belum ada session
$currentCurrency = $_SESSION['currency'] ?? 'IDR';

require_once __DIR__ . '/config/database.php';

$brandName       = 'PASTPRESENTFURTHER';
$brandLogo       = '11newlogo.PNG';

/* ── helpers ─────────────────────────────────────────── */
function tableExists(PDO $pdo, string $table): bool
{
    try {
        $stmt = $pdo->query("SHOW TABLES LIKE '{$table}'");
        return (bool) $stmt->fetchColumn();
    } catch (Throwable $e) { return false; }
}

/* ── schema detection ────────────────────────────────── */
$tableReady = tableExists($pdo, 'lookbook_photos');

/* ── query photos grouped by year ────────────────────── */
$yearGroups = [];
if ($tableReady) {
    try {
        // Get distinct years + counts (descending)
        $yearStmt = $pdo->query(
            "SELECT year, COUNT(*) AS photo_count
             FROM lookbook_photos
             WHERE is_active = 1
             GROUP BY year
             ORDER BY year DESC"
        );
        $yearList = $yearStmt->fetchAll(PDO::FETCH_ASSOC);

        // For each year, fetch photos
        $photoStmt = $pdo->prepare(
            "SELECT id, year, photo_path, caption, sort_order
             FROM lookbook_photos
             WHERE year = :year AND is_active = 1
             ORDER BY sort_order ASC, id ASC"
        );

        // Year titles (one title per year, shown below the year heading)
        $yearTitles = [];
        if (tableExists($pdo, 'lookbook_year_titles')) {
            $titleRows = $pdo->query('SELECT year, title FROM lookbook_year_titles')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($titleRows as $tr) {
                $yearTitles[(int) $tr['year']] = $tr['title'];
            }
        }

        foreach ($yearList as $y) {
            $yearVal = (int) $y['year'];
            $photoStmt->execute(['year' => $yearVal]);
            $photos = $photoStmt->fetchAll(PDO::FETCH_ASSOC);
            $yearGroups[] = [
                'year'  => $yearVal,
                'count' => (int) $y['photo_count'],
                'title' => $yearTitles[$yearVal] ?? null,
                'photos' => $photos,
            ];
        }
    } catch (Throwable $e) {
        $yearGroups = [];
    }
}

/* ── categories (for Shop All dropdown) ──────────────── */
$categories = [];
$hasCategoriesTable = tableExists($pdo, 'categories');
$productColumns     = [];
try { $productColumns = $pdo->query("SHOW COLUMNS FROM products")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) {}
$hasCategoryId   = false;
$hasCategoryText = false;
foreach ($productColumns as $col) {
    if ($col['Field'] === 'category_id') $hasCategoryId = true;
    if ($col['Field'] === 'category')    $hasCategoryText = true;
}
$joinCategory = $hasCategoriesTable && $hasCategoryId;
if ($joinCategory) {
    try {
        $catStmt = $pdo->query("SELECT name, slug FROM categories ORDER BY id ASC");
        $categories = $catStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
} elseif ($hasCategoryText) {
    try {
        $catStmt = $pdo->query("SELECT DISTINCT category AS name, LOWER(REPLACE(category, ' ', '-')) AS slug FROM products WHERE category IS NOT NULL AND category <> '' ORDER BY category ASC");
        $categories = $catStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
}

?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= htmlspecialchars($brandName) ?> — Lookbook</title>
  <style>
@import url('https://fonts.googleapis.com/css2?family=JetBrains+Mono:ital,wght@0,100..800;1,100..800&display=swap');
/* ── reset ───────────────────────────────────────────── */
*{margin:0;padding:0;box-sizing:border-box}
html{scroll-behavior:smooth}
body{background:#fff;color:#111;font-family:'JetBrains Mono',monospace;text-transform:uppercase;animation:pageFadeIn .4s ease forwards;letter-spacing:.04em}
body.lock-scroll{overflow:hidden}
a{color:inherit;text-decoration:none}
img{display:block;width:100%}
button,input{font:inherit}
button{cursor:pointer}

/* ── NAVBAR ──────────────────────────────────────────── */
.navbar{width:100%;height:44px;background:#fff;display:flex;align-items:center;justify-content:space-between;padding:0 28px;position:sticky;top:0;z-index:60}
.nav-left{display:flex;align-items:center;gap:0}
.brand-mark img{height:32px;width:auto;display:block;border-radius:50%}
.nav-center{position:absolute;left:50%;transform:translateX(-50%);display:flex;align-items:center}
.nav-right{display:flex;align-items:center;gap:28px;margin-left:auto}
.brand-mark{font-size:22px;font-weight:300;letter-spacing:.08em;color:#111;line-height:1}
.menu-icon-wrap{width:28px;height:12px;display:flex;flex-direction:column;justify-content:center;gap:5px;cursor:pointer;background:none;border:none}
.menu-icon-wrap span{display:block;height:1px;background:#111;width:100%}
.nav-btn{background:none;border:none;font-size:10px;letter-spacing:.12em;color:#111;cursor:pointer;text-transform:uppercase}
.nav-count{font-size:10px;letter-spacing:.08em}

/* ── SEARCH ──────────────────────────────────────────── */
.search-form{display:flex;align-items:center;gap:4px}
.search-form input{background:transparent;border:none;outline:none;color:#111;width:80px;font-size:10px;text-transform:uppercase;letter-spacing:.08em}
.search-form input::placeholder{color:#aaa}
.search-form button{background:transparent;border:none;color:#111;font-size:12px;line-height:1;padding:0}

/* ── OVERLAY + MENU ──────────────────────────────────── */
.overlay{position:fixed;inset:0;background:rgba(0,0,0,.15);opacity:0;visibility:hidden;transition:opacity .2s,visibility .2s;z-index:70}
.overlay.active{opacity:1;visibility:visible}
.menu-panel{position:fixed;top:0;left:0;width:300px;height:100vh;background:#fff;transform:translateX(-100%);transition:transform .25s ease;z-index:80;display:flex;flex-direction:column}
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

.dropdown-toggle{background:none;border:none;font-size:10px;letter-spacing:.1em;color:#111;text-transform:uppercase;cursor:pointer;display:flex;align-items:center;justify-content:space-between;width:100%;text-align:left;font-family:inherit;padding:0;transition:opacity .15s}
.dropdown-toggle:hover{opacity:.4}
.dropdown-toggle::after{content:'+';font-size:10px;font-weight:300;transition:transform 0.25s ease}
.dropdown.open .dropdown-toggle::after{transform:rotate(45deg)}
.dropdown-menu{display:none;flex-direction:column;gap:16px;padding-left:12px;margin-top:16px;border-left:1px solid #eee;margin-left:4px}
.dropdown.open .dropdown-menu{display:flex;animation:pageFadeIn .3s ease forwards}

.menu-nav-secondary{display:flex;flex-direction:column;gap:16px;margin-top:auto;padding-top:20px}
.menu-nav-secondary a{font-size:10px;letter-spacing:.1em;color:#888;transition:color .15s}
.menu-nav-secondary a:hover{color:#111}

/* ── CART SIDEBAR ────────────────────────────────────── */
.cart-panel{position:fixed;top:0;right:0;width:360px;max-width:100%;height:100vh;background:#fff;transform:translateX(100%);transition:transform .25s ease;z-index:80;display:flex;flex-direction:column}
.cart-panel.active{transform:translateX(0)}
.cart-head{height:44px;display:flex;align-items:center;justify-content:space-between;padding:0 28px;flex-shrink:0;border-bottom:1px solid #f0f0f0}
.cart-title{font-size:10px;letter-spacing:.12em}
.cart-body{flex:1;overflow-y:auto;padding:24px 28px}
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
.cart-foot{padding:20px 28px;border-top:1px solid #f0f0f0;flex-shrink:0}
.cart-total{display:flex;justify-content:space-between;align-items:baseline;font-size:10px;margin-bottom:16px;letter-spacing:.08em}
.cart-total strong{font-size:12px;letter-spacing:.06em}
.cart-checkout-btn{display:block;width:100%;min-height:44px;background:#111;color:#fff;border:none;font-size:10px;letter-spacing:.14em;cursor:pointer}
.cart-checkout-btn:hover{background:#000}
.cart-checkout-btn:disabled{background:#ddd;cursor:not-allowed}

/* ── ACCOUNT MODAL ───────────────────────────────────── */
.account-popup{position:fixed;inset:0;z-index:100;display:flex;align-items:center;justify-content:center;padding:20px;pointer-events:none}
.account-popup.active{pointer-events:auto}
.account-popup__backdrop{position:absolute;inset:0;background:rgba(0,0,0,.2);opacity:0;transition:opacity .2s}
.account-popup.active .account-popup__backdrop{opacity:1}
.account-popup__dialog{position:relative;width:100%;max-width:380px;background:#fff;padding:40px 36px;opacity:0;transform:translateY(12px);transition:opacity .2s,transform .2s}
.account-popup.active .account-popup__dialog{opacity:1;transform:translateY(0)}
.account-popup__eyebrow{margin-bottom:6px;font-size:9px;letter-spacing:.18em;color:#aaa;text-align:center}
.account-popup__title{margin:0 0 28px;font-size:14px;font-weight:400;letter-spacing:.14em;text-align:center}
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

/* ── STATEMENT ───────────────────────────────────────── */
.statement{padding:60px 28px;max-width:820px}
.statement p{font-size:9px;line-height:1.9;letter-spacing:.06em;color:#444;font-weight:400}
.statement-cta{display:inline-block;margin-top:28px;font-size:9px;letter-spacing:.16em;color:#111;border-bottom:1px solid #111;padding-bottom:2px;transition:opacity .2s}
.statement-cta:hover{opacity:.4}

/* ── LOOKBOOK PER-YEAR ───────────────────────────────── */
.lookbook-year{position:relative;padding:48px 28px 60px;border-bottom:1px solid #f0f0f0}
.lookbook-year:first-of-type{padding-top:24px}
.year-head{display:flex;justify-content:space-between;align-items:baseline;margin-bottom:24px;letter-spacing:.14em}
.year-head h2{margin:0;font-size:14px;font-weight:400;letter-spacing:.18em;color:#111}
.year-head .year-title{margin:6px 0 0;font-size:10px;letter-spacing:.08em;color:#888;text-transform:none;font-weight:400}
.year-head .count{font-size:10px;letter-spacing:.1em;color:#888}

.photo-strip{display:flex;align-items:flex-start;gap:14px;overflow-x:auto;scroll-snap-type:x mandatory;scroll-behavior:smooth;-webkit-overflow-scrolling:touch;padding:4px 0 24px;scrollbar-width:none}
.photo-strip::-webkit-scrollbar{display:none}
/* Tile mengikuti rasio asli foto (tidak dipaksa 3:4 lagi) dan tidak pernah crop.
   height dibatasi supaya strip tetap rapi & seragam tinggi, width menyesuaikan. */
.photo-tile{flex:0 0 auto;height:420px;max-width:min(80vw,420px);overflow:hidden;background:#f7f7f5;scroll-snap-align:start;position:relative;display:flex;align-items:center;justify-content:center}
.photo-tile img{width:auto;height:100%;max-width:100%;object-fit:contain;object-position:center;transition:transform .4s ease,opacity .3s ease}
.photo-tile:hover img{transform:scale(1.03)}

.scroll-arrow{position:absolute;top:50%;transform:translateY(calc(-50% + 12px));width:40px;height:40px;border:1px solid #111;background:rgba(255,255,255,.95);color:#111;font-size:14px;cursor:pointer;z-index:5;display:flex;align-items:center;justify-content:center;transition:background .15s,color .15s}
.scroll-arrow:hover{background:#111;color:#fff}
.scroll-arrow--left{left:18px}
.scroll-arrow--right{right:18px}
.scroll-arrow[disabled]{opacity:.25;cursor:not-allowed;background:rgba(255,255,255,.95);color:#111}

.empty-state{padding:120px 28px;text-align:center;color:#bbb;font-size:11px;letter-spacing:.1em}
.empty-state .icon{font-size:36px;margin-bottom:14px;opacity:.5;display:block}

/* ── YEAR JUMP ANCHORS ───────────────────────────────── */
.year-jump{display:flex;gap:14px;flex-wrap:wrap;padding:24px 28px;border-bottom:1px solid #f0f0f0}
.year-jump a{font-size:10px;letter-spacing:.14em;color:#888;border-bottom:1px solid transparent;padding-bottom:2px;transition:color .15s,border-color .15s}
.year-jump a:hover{color:#111;border-bottom-color:#111}

/* ── TOAST ───────────────────────────────────────────── */
.toast-container{position:fixed;bottom:24px;right:24px;z-index:200;display:flex;flex-direction:column;gap:6px;pointer-events:none}
.toast{background:#111;color:#fff;padding:10px 16px;font-size:10px;letter-spacing:.1em;opacity:0;transform:translateY(8px);transition:opacity .2s,transform .2s;pointer-events:none;max-width:260px}
.toast.show{opacity:1;transform:translateY(0)}

/* ── FOOTER ──────────────────────────────────────────── */
.footer{padding:28px;border-top:1px solid #f0f0f0}
.footer-bottom{display:flex;justify-content:center;align-items:center;gap:12px;flex-wrap:wrap}
.footer-copy{font-size:9px;color:#bbb;letter-spacing:.08em;text-transform:none;text-align:center}

/* ── RESPONSIVE ──────────────────────────────────────── */
@media(max-width:900px){
  .photo-tile{height:320px;max-width:88vw}
  .scroll-arrow{width:36px;height:36px}
}

@media(max-width:560px){
  .navbar{padding:0 18px}
  .nav-right .search-form,
  .nav-right #openAccountBtn { display: none; }
  .statement,.lookbook-year,.year-jump,.footer{padding-left:18px;padding-right:18px}
  .photo-tile{height:60vh;max-width:92vw}
  .scroll-arrow{display:none}
  .cart-body,.cart-foot,.cart-head{padding-left:18px;padding-right:18px}
  .account-popup__dialog{padding:32px 20px}
  .toast-container{right:12px;bottom:12px;left:12px}
  .toast{max-width:100%}
  .footer-bottom{flex-direction:column;align-items:center;text-align:center;gap:10px}
  .year-head h2{font-size:12px}
}

/* ── ANIMATIONS ──────────────────────────────────────── */
@keyframes pageFadeIn{from{opacity:0}to{opacity:1}}
@keyframes productFadeIn{from{opacity:0}to{opacity:1}}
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
        <input type="text" name="search" placeholder="SEARCH" aria-label="Search products">
        <button type="submit" aria-label="Search">&#8594;</button>
      </form>

      <nav class="menu-nav-primary">
        <div class="dropdown" id="shopDropdown">
          <button class="dropdown-toggle" id="shopDropdownBtn" aria-expanded="false">Shop All</button>
          <div class="dropdown-menu" id="shopDropdownMenu">
            <a href="index.php">Shop</a>
            <?php foreach ($categories as $cat): ?>
              <a href="index.php?category=<?= urlencode((string)$cat['slug']) ?>"><?= htmlspecialchars((string)$cat['name']) ?></a>
            <?php endforeach; ?>
          </div>
        </div>
        <a href="#" id="menuOpenAccountBtn">Account</a>
        <a href="lookbook.php">LookBook</a>
        <a href="research.php">Further Research</a>

        <div class="dropdown" id="currencyDropdown">
          <button class="dropdown-toggle" id="currencyDropdownBtn" aria-expanded="false">Currency (<?= $currentCurrency ?>)</button>
          <div class="dropdown-menu">
            <a href="?currency=IDR">IDR - Rupiah</a>
            <a href="?currency=USD">USD - US Dollar</a>
          </div>
        </div>
      </nav>

      <nav class="menu-nav-secondary">
        <a href="contact.php">CONTACT</a>
        <a href="stockist.php">STOCKIST</a>
        <a href="about.php">ABOUT</a>
        <a href="shipping.php">SHIPPING</a>
        <a href="legal.php">LEGAL</a>
      </nav>
    </div>
  </aside>

  <aside class="cart-panel" id="cartPanel" aria-label="Shopping cart">
    <div class="cart-head">
      <div class="cart-title">Cart (<span id="cartCount">0</span>)</div>
      <button class="nav-btn" id="closeCart" aria-label="Close cart">×</button>
    </div>
    <div class="cart-body" id="cartBody">
      <div class="cart-empty">
        <span>Your cart is empty</span>
      </div>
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


  <?php if (count($yearGroups) >= 2): ?>
  <nav class="year-jump" aria-label="Jump to year">
    <?php foreach ($yearGroups as $group): ?>
      <a href="#year-<?= (int) $group['year'] ?>"><?= (int) $group['year'] ?></a>
    <?php endforeach; ?>
  </nav>
  <?php endif; ?>

  <?php if (!$tableReady): ?>
    <div class="empty-state">
      <span class="icon">○</span>
      Lookbook coming soon.
    </div>
  <?php elseif (!$yearGroups): ?>
    <div class="empty-state">
      <span class="icon">○</span>
      No lookbook photos yet.
    </div>
  <?php else: ?>
    <?php foreach ($yearGroups as $group): ?>
      <section class="lookbook-year" id="year-<?= (int) $group['year'] ?>" aria-label="Lookbook <?= (int) $group['year'] ?>">
        <div class="year-head">
          <div>
            <h2><?= (int) $group['year'] ?></h2>
            <?php if (!empty($group['title'])): ?>
              <p class="year-title"><?= htmlspecialchars($group['title']) ?></p>
            <?php endif; ?>
          </div>
        </div>

        <button type="button" class="scroll-arrow scroll-arrow--left" aria-label="Previous photos">←</button>
        <div class="photo-strip">
          <?php foreach ($group['photos'] as $photo): ?>
            <a class="photo-tile" href="<?= htmlspecialchars((string)$photo['photo_path']) ?>" target="_blank" rel="noopener">
              <img src="<?= htmlspecialchars((string)$photo['photo_path']) ?>" alt="Lookbook <?= (int) $group['year'] ?>" loading="lazy">
              <!-- Caption telah dihapus dari sini -->
            </a>
          <?php endforeach; ?>
        </div>
        <button type="button" class="scroll-arrow scroll-arrow--right" aria-label="Next photos">→</button>
      </section>
    <?php endforeach; ?>
  <?php endif; ?>

  <footer class="footer" aria-label="Site footer">
    <div class="footer-bottom">
      <span class="footer-copy">© 2025 PASTPRESENTFURTHER - VAT: 0607250040631 - S.L Village Klapanunggal Bogor West Java, 16871 • Development by Cantum Studio</span>
    </div>
  </footer>

  <script>
  (function () {
    'use strict';

    // Currency (cart total formatting only — no products on this page)
    const CURRENT_CURRENCY = '<?= $currentCurrency ?>';

    const body         = document.body;
    const overlay      = document.getElementById('overlay');
    const menuPanel    = document.getElementById('menuPanel');
    const cartPanel    = document.getElementById('cartPanel');
    const accountPopup = document.getElementById('accountPopup');

    let cartItems = JSON.parse(localStorage.getItem('ppf_cart') || '[]');

    function showToast(msg) {
      const container = document.getElementById('toastContainer');
      const t = document.createElement('div');
      t.className = 'toast';
      t.textContent = msg;
      container.appendChild(t);
      requestAnimationFrame(() => { requestAnimationFrame(() => { t.classList.add('show'); }); });
      setTimeout(() => { t.classList.remove('show'); setTimeout(() => t.remove(), 250); }, 2600);
    }

    function setOverlay(active) {
      overlay.classList.toggle('active', active);
      body.classList.toggle('lock-scroll', active);
    }

    function anyPanelOpen() {
      return menuPanel.classList.contains('active') ||
             cartPanel.classList.contains('active') ||
             accountPopup.classList.contains('active');
    }

    function closeAll() {
      menuPanel.classList.remove('active');
      cartPanel.classList.remove('active');
      accountPopup.classList.remove('active');
    }

    function openMenu()  { closeAll(); menuPanel.classList.add('active');  setOverlay(true); }
    function openCart()  { closeAll(); cartPanel.classList.add('active');  setOverlay(true); }
    function openAccount() { closeAll(); accountPopup.classList.add('active'); setOverlay(true); }

    document.getElementById('menuToggle').addEventListener('click', openMenu);
    document.getElementById('closeMenu').addEventListener('click', () => { menuPanel.classList.remove('active'); if (!anyPanelOpen()) setOverlay(false); });
    document.getElementById('openCartBtn').addEventListener('click', openCart);
    document.getElementById('closeCart').addEventListener('click', () => { cartPanel.classList.remove('active'); if (!anyPanelOpen()) setOverlay(false); });
    document.getElementById('openAccountBtn').addEventListener('click', openAccount);

    /* Dropdowns */
    document.querySelectorAll('.dropdown-toggle').forEach(btn => {
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        this.parentElement.classList.toggle('open');
        const expanded = this.getAttribute('aria-expanded') === 'true';
        this.setAttribute('aria-expanded', !expanded);
      });
    });

    document.getElementById('menuOpenAccountBtn').addEventListener('click', (e) => {
      e.preventDefault();
      openAccount();
    });

    document.getElementById('closeAccountBtn').addEventListener('click', () => { accountPopup.classList.remove('active'); if (!anyPanelOpen()) setOverlay(false); });
    document.getElementById('accountBackdrop').addEventListener('click', () => { accountPopup.classList.remove('active'); if (!anyPanelOpen()) setOverlay(false); });

    overlay.addEventListener('click', () => { closeAll(); setOverlay(false); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') { closeAll(); setOverlay(false); } });

    /* Account tabs */
    document.querySelectorAll('.account-tab').forEach(tab => {
      tab.addEventListener('click', function () {
        document.querySelectorAll('.account-tab').forEach(t => { t.classList.remove('active'); t.setAttribute('aria-selected','false'); });
        this.classList.add('active'); this.setAttribute('aria-selected','true');
        const target = this.dataset.tab;
        document.getElementById('tabLogin').style.display    = target === 'login'    ? '' : 'none';
        document.getElementById('tabRegister').style.display = target === 'register' ? '' : 'none';
      });
    });

    document.getElementById('loginBtn').addEventListener('click', function () {
      const email = document.getElementById('loginEmail').value.trim();
      const pass  = document.getElementById('loginPassword').value;
      const msg   = document.getElementById('loginMsg');
      if (!email || !pass) { msg.className='account-msg error'; msg.textContent='Please fill in all fields.'; msg.style.display='block'; return; }
      msg.className='account-msg success'; msg.textContent='Redirecting...'; msg.style.display='block';
      setTimeout(() => { window.location.href = 'login.php?email=' + encodeURIComponent(email); }, 800);
    });
    document.getElementById('registerBtn').addEventListener('click', function () {
      const name  = document.getElementById('regName').value.trim();
      const email = document.getElementById('regEmail').value.trim();
      const pass  = document.getElementById('regPassword').value;
      const msg   = document.getElementById('registerMsg');
      if (!name || !email || !pass) { msg.className='account-msg error'; msg.textContent='Please fill in all fields.'; msg.style.display='block'; return; }
      msg.className='account-msg success'; msg.textContent='Redirecting...'; msg.style.display='block';
      setTimeout(() => { window.location.href = 'register.php?email=' + encodeURIComponent(email) + '&name=' + encodeURIComponent(name); }, 800);
    });

    /* Cart */
    function saveCart() { localStorage.setItem('ppf_cart', JSON.stringify(cartItems)); }

    function formatCurrencyJS(amount) {
      if (CURRENT_CURRENCY === 'USD') {
        return '$' + parseFloat(amount).toFixed(2);
      }
      return 'RP ' + Math.round(amount).toLocaleString('id-ID');
    }

    function renderCart() {
      const body  = document.getElementById('cartBody');
      const foot  = document.getElementById('cartFoot');
      const count = cartItems.reduce((s, i) => s + i.qty, 0);
      const total = cartItems.reduce((s, i) => s + i.price * i.qty, 0);

      document.getElementById('cartCount').textContent    = count;
      document.getElementById('navCartCount').textContent = count;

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
          if (action === 'inc') { cartItems[idx].qty++; }
          else if (action === 'dec') { cartItems[idx].qty--; if (cartItems[idx].qty <= 0) cartItems.splice(idx, 1); }
          else if (action === 'remove') { cartItems.splice(idx, 1); }
          saveCart(); renderCart();
        });
      });
    }

    document.getElementById('checkoutBtn').addEventListener('click', () => {
      window.location.href = 'checkout.php';
    });

    renderCart();

    /* Photo strip scroll arrows */
    document.querySelectorAll('.lookbook-year').forEach(section => {
      const strip = section.querySelector('.photo-strip');
      const left  = section.querySelector('.scroll-arrow--left');
      const right = section.querySelector('.scroll-arrow--right');
      if (!strip || !left || !right) return;

      function tileWidth() {
        const tile = strip.querySelector('.photo-tile');
        if (!tile) return 320;
        const styles = window.getComputedStyle(strip);
        const gap = parseFloat(styles.columnGap || styles.gap || '0') || 0;
        return tile.getBoundingClientRect().width + gap;
      }

      function updateArrows() {
        left.disabled  = strip.scrollLeft <= 1;
        right.disabled = strip.scrollLeft + strip.clientWidth >= strip.scrollWidth - 1;
      }

      left.addEventListener('click', () => { strip.scrollBy({ left: -tileWidth(), behavior: 'smooth' }); });
      right.addEventListener('click', () => { strip.scrollBy({ left:  tileWidth(), behavior: 'smooth' }); });
      strip.addEventListener('scroll', updateArrows);
      window.addEventListener('resize', updateArrows);
      // initial state after layout
      requestAnimationFrame(updateArrows);
    });

  })();
  </script>
</body>
</html>
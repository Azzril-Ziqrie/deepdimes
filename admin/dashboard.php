<?php
require_once __DIR__ . '/../config/database.php';

$totalProducts = (int) $pdo->query('SELECT COUNT(*) FROM products')->fetchColumn();
$totalActiveProducts = (int) $pdo->query('SELECT COUNT(*) FROM products WHERE is_active = 1')->fetchColumn();
$totalDraftProducts = (int) $pdo->query('SELECT COUNT(*) FROM products WHERE is_active = 0')->fetchColumn();
$totalImages = (int) $pdo->query('SELECT COUNT(*) FROM product_images')->fetchColumn();

$totalOrders = (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();
$totalPendingOrders = (int) $pdo->query("
    SELECT COUNT(*)
    FROM orders
    WHERE payment_status IN ('pending', 'waiting_verification')
")->fetchColumn();
$totalApprovedOrders = (int) $pdo->query("
    SELECT COUNT(*)
    FROM orders
    WHERE payment_status = 'paid'
")->fetchColumn();
$totalRejectedOrders = (int) $pdo->query("
    SELECT COUNT(*)
    FROM orders
    WHERE payment_status = 'failed'
")->fetchColumn();

$recentProducts = $pdo->query(
    'SELECT id, name, slug, thumbnail, is_active, created_at
     FROM products
     ORDER BY id DESC
     LIMIT 8'
)->fetchAll(PDO::FETCH_ASSOC);

$recentApprovedOrders = $pdo->query(
    "SELECT
        id,
        order_number,
        full_name,
        email,
        currency,
        grand_total,
        payment_status,
        fulfillment_status,
        payment_verified_at,
        created_at
     FROM orders
     WHERE payment_status = 'paid'
     ORDER BY payment_verified_at DESC, id DESC
     LIMIT 8"
)->fetchAll(PDO::FETCH_ASSOC);

$recentPendingOrders = $pdo->query(
    "SELECT
        id,
        order_number,
        full_name,
        email,
        currency,
        grand_total,
        payment_status,
        fulfillment_status,
        created_at
     FROM orders
     WHERE payment_status IN ('pending', 'waiting_verification')
     ORDER BY id DESC
     LIMIT 8"
)->fetchAll(PDO::FETCH_ASSOC);

function formatDashboardMoney(string $currency, float $amount): string
{
    return strtoupper($currency) . ' ' . number_format($amount, 2, '.', ',');
}

function paymentBadgeClass(string $status): string
{
    $status = strtolower(trim($status));
    if ($status === 'paid') return 'paid';
    if ($status === 'waiting_verification') return 'waiting';
    if ($status === 'failed') return 'failed';
    return 'pending';
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>pastpresentfurther — Admin Dashboard</title>
  <style>
    * { box-sizing: border-box; }
    html, body { margin: 0; padding: 0; }
    body {
      font-family: Arial, Helvetica, sans-serif;
      background: #ffffff;
      color: #111;
    }
    a { color: inherit; text-decoration: none; }

    /* ── TOPBAR ────────────────────────────────────────── */
    .topbar {
      height: 74px;
      display: grid;
      grid-template-columns: 1fr auto 1fr;
      align-items: center;
      padding: 0 22px;
      background: #ffffff;
      border-bottom: 1px solid #d8d5ce;
      position: sticky;
      top: 0;
      z-index: 20;
    }
    .topbar__left, .topbar__right {
      display: flex;
      align-items: center;
      gap: 18px;
    }
    .topbar__right { justify-content: flex-end; }
    .logo {
      width: 140px;
      justify-self: center;
      display: flex;
      align-items: center;
      justify-content: center;
    }
    .logo img {
      width: 100%;
      height: 36px;
      object-fit: contain;
    }
    .nav-link {
      font-size: 12px;
      text-transform: uppercase;
      letter-spacing: .6px;
    }

    /* ── WRAPPER ──────────────────────────────────────── */
    .wrap {
      max-width: 1440px;
      margin: 0 auto;
      border-left: 1px solid #d8d5ce;
      border-right: 1px solid #d8d5ce;
      min-height: calc(100vh - 74px);
    }

    /* ── HERO ─────────────────────────────────────────── */
    .hero {
      padding: 22px 20px;
      border-bottom: 1px solid #d8d5ce;
      display: grid;
      grid-template-columns: 1.2fr .8fr;
      gap: 0;
    }
    .hero-left, .hero-right { min-width: 0; }
    .hero-right {
      border-left: 1px solid #d8d5ce;
      padding-left: 20px;
    }
    .eyebrow {
      font-size: 12px;
      text-transform: uppercase;
      letter-spacing: .7px;
      margin-bottom: 14px;
    }
    .headline {
      margin: 0;
      font-size: 36px;
      line-height: 1.08;
      text-transform: uppercase;
      font-weight: 400;
      max-width: 620px;
    }
    .subcopy {
      margin: 18px 0 0;
      max-width: 560px;
      font-size: 14px;
      line-height: 1.7;
      color: #555;
    }
    .hero-actions {
      display: flex;
      gap: 10px;
      flex-wrap: wrap;
      margin-top: 24px;
    }
    .btn, .btn-secondary {
      height: 48px;
      border: 1px solid #111;
      background: #111;
      color: #fff;
      padding: 0 18px;
      text-transform: uppercase;
      font-size: 12px;
      letter-spacing: .6px;
      display: inline-flex;
      align-items: center;
      justify-content: center;
    }
    .btn-secondary {
      background: #faf9f5;
      color: #111;
      border-color: #d8d5ce;
    }
    .btn-secondary:hover { background: #f4f2ec; }

    /* ── STATS GRID ───────────────────────────────────── */
    .stats {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 0;
      border-top: 1px solid #d8d5ce;
      border-left: 1px solid #d8d5ce;
      margin-top: 10px;
    }
    .stat-card {
      border-right: 1px solid #d8d5ce;
      border-bottom: 1px solid #d8d5ce;
      padding: 20px;
      min-height: 120px;
      background: #faf9f5;
    }
    .stat-label {
      font-size: 12px;
      text-transform: uppercase;
      letter-spacing: .7px;
      margin-bottom: 18px;
      color: #777;
    }
    .stat-value {
      font-size: 34px;
      line-height: 1;
      text-transform: uppercase;
    }

    /* ── SECTION GRID ─────────────────────────────────── */
    .section-grid {
      display: grid;
      grid-template-columns: 1fr 1fr;
    }
    .section {
      min-width: 0;
      border-right: 1px solid #d8d5ce;
      border-bottom: 1px solid #d8d5ce;
    }
    .section:nth-child(2n) { border-right: 0; }
    .section-head {
      padding: 18px 20px;
      border-bottom: 1px solid #d8d5ce;
      text-transform: uppercase;
      letter-spacing: .7px;
      font-size: 13px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      background: #faf9f5;
    }
    .section-body {
      padding: 20px;
      background: #ffffff;
    }

    /* ── MENU CARDS ───────────────────────────────────── */
    .menu-list { display: grid; gap: 12px; }
    .menu-card {
      border: 1px solid #d8d5ce;
      background: #faf9f5;
      padding: 18px;
      transition: transform .2s ease, border-color .2s ease;
    }
    .menu-card:hover {
      transform: translateY(-2px);
      border-color: #111;
    }
    .menu-title {
      margin: 0 0 8px;
      font-size: 14px;
      text-transform: uppercase;
      letter-spacing: .6px;
    }
    .menu-desc {
      margin: 0;
      font-size: 13px;
      line-height: 1.7;
      color: #666;
    }

    /* ── TABLE ────────────────────────────────────────── */
    .table-wrap {
      overflow: auto;
      border: 1px solid #d8d5ce;
      background: #faf9f5;
    }
    table { width: 100%; border-collapse: collapse; min-width: 720px; }
    th, td {
      border-bottom: 1px solid #e8e6df;
      padding: 14px 12px;
      text-align: left;
      font-size: 13px;
      vertical-align: middle;
    }
    th {
      text-transform: uppercase;
      letter-spacing: .6px;
      font-size: 12px;
      background: #f4f2ec;
    }
    .thumb-mini {
      width: 54px;
      height: 54px;
      border: 1px solid #e0ddd5;
      background: #fff;
      object-fit: cover;
    }

    /* ── STATUS BADGES ────────────────────────────────── */
    .status {
      display: inline-block;
      padding: 6px 10px;
      border: 1px solid #d8d5ce;
      font-size: 11px;
      text-transform: uppercase;
      letter-spacing: .5px;
      background: #faf9f5;
    }
    .status.live, .status.paid { border-color: #111; background: #f4f2ec; }
    .status.waiting { border-color: #888; background: #f4f2ec; }
    .status.failed { border-color: #aaa; background: #faf9f5; }
    .status.pending { border-color: #d8d5ce; background: #faf9f5; }

    .mini-link {
      font-size: 11px;
      text-transform: uppercase;
      letter-spacing: .6px;
      color: #666;
    }

    /* ── RESPONSIVE ───────────────────────────────────── */
    @media (max-width: 980px) {
      .hero, .section-grid { grid-template-columns: 1fr; }
      .hero-right, .section { border-left: 0; border-right: 0; }
      .hero-right { padding-left: 0; margin-top: 20px; }
      .section { border-bottom: 1px solid #d8d5ce; }
    }
    @media (max-width: 640px) {
      .topbar { padding: 0 16px; }
      .headline { font-size: 28px; }
      .stats { grid-template-columns: 1fr; }
      .hero-actions { flex-direction: column; }
    }
  </style>
</head>
<body>

  <!-- TOPBAR -->
  <header class="topbar">
    <div class="topbar__left">
      <a href="../index.php" class="nav-link">Storefront</a>
    </div>
    <a href="../index.php" class="logo" aria-label="pastpresentfurther home">
      <img src="../1122logoppfp.png" alt="pastpresentfurther logo">
    </a>
    <div class="topbar__right">
      <span class="nav-link">Admin Dashboard</span>
    </div>
  </header>

  <!-- MAIN CONTENT -->
  <main class="wrap">

    <!-- HERO SECTION -->
    <section class="hero">
      <div class="hero-left">
        <div class="eyebrow">pastpresentfurther Admin</div>
        <h1 class="headline">Manage products, monitor orders, and review payment confirmations.</h1>
        <p class="subcopy">
          Use this dashboard to control your storefront, review payment submissions, approve orders,
          and monitor all approved orders in one clean admin panel.
        </p>
        <div class="hero-actions">
          <a href="dashboard-product.php" class="btn">Open Product Manager</a>
          <a href="dashboard-orders.php" class="btn-secondary">Open Orders</a>
          <a href="../index.php" class="btn-secondary">View Storefront</a>
        </div>
      </div>

      <div class="hero-right">
        <div class="stats">
          <div class="stat-card">
            <div class="stat-label">Total Products</div>
            <div class="stat-value"><?= $totalProducts ?></div>
          </div>
          <div class="stat-card">
            <div class="stat-label">Active Products</div>
            <div class="stat-value"><?= $totalActiveProducts ?></div>
          </div>
          <div class="stat-card">
            <div class="stat-label">Total Orders</div>
            <div class="stat-value"><?= $totalOrders ?></div>
          </div>
          <div class="stat-card">
            <div class="stat-label">Approved Orders</div>
            <div class="stat-value"><?= $totalApprovedOrders ?></div>
          </div>
          <div class="stat-card">
            <div class="stat-label">Waiting Review</div>
            <div class="stat-value"><?= $totalPendingOrders ?></div>
          </div>
          <div class="stat-card">
            <div class="stat-label">Rejected Payments</div>
            <div class="stat-value"><?= $totalRejectedOrders ?></div>
          </div>
          <div class="stat-card">
            <div class="stat-label">Draft Products</div>
            <div class="stat-value"><?= $totalDraftProducts ?></div>
          </div>
          <div class="stat-card">
            <div class="stat-label">Gallery Images</div>
            <div class="stat-value"><?= $totalImages ?></div>
          </div>
        </div>
      </div>
    </section>

    <!-- SECTION GRID -->
    <section class="section-grid">

      <!-- ADMIN MENU -->
      <div class="section">
        <div class="section-head">Admin Menu</div>
        <div class="section-body">
          <div class="menu-list">
            <a href="dashboard-product.php" class="menu-card">
              <h2 class="menu-title">Product Manager</h2>
              <p class="menu-desc">Create products, upload thumbnails, upload detail gallery images, and manage prices for IDR, MYR, and SGD.</p>
            </a>
            <a href="dashboard-size.php" class="menu-card">
              <h2 class="menu-title">Manage Sizes</h2>
              <p class="menu-desc">Add sizes and maintain size-related product stock variants for each product.</p>
            </a>
            <a href="dashboard-orders.php" class="menu-card">
              <h2 class="menu-title">Order Manager</h2>
              <p class="menu-desc">Review payment proof uploads, approve or reject payments, and monitor approved orders from the orders table.</p>
            </a>
            <a href="send-resi.php" class="menu-card">
              <h2 class="menu-title">Send Resi</h2>
              <p class="menu-desc">Create automatic receipt sending via email.</p>
            </a>
            <a href="set-diskon.php" class="menu-card">
              <h2 class="menu-title">Set Diskon</h2>
              <p class="menu-desc">Set product discount and strikethrough price for promotions.</p>
            </a>
            <a href="dashboard-categories.php" class="menu-card">
              <h2 class="menu-title">Manage Categories</h2>
              <p class="menu-desc">Create and manage product categories for your storefront.</p>
            </a>
            <a href="dashboard-hero.php" class="menu-card">
              <h2 class="menu-title">Hero Slides Manager</h2>
              <p class="menu-desc">Add, edit, and remove the photos shown in the homepage hero carousel with title, subtitle, and button.</p>
            </a>
            <a href="admin_products.php" class="menu-card">
              <h2 class="menu-tittle">Set the product layout</h2>
              <p class="menu-desc">set product position in index and in shop</p>
            </a>
            <a href="../index.php" class="menu-card">
               <h2 class="menu-title">Storefront Preview</h2>
               <p class="menu-desc">Open the public store page and check the latest product grid, search, payment popup flow, and storefront layout.</p>
             </a>
             <a href="lookbook.php" class="menu-card">
               <h2 class="menu-title">Lookbook Manager</h2>
               <p class="menu-desc">Manage lookbook collections and images for the public lookbook page.</p>
             </a>
             <a href="dashboard-blogs.php" class="menu-card">
               <h2 class="menu-title">Research / Blog Manager</h2>
               <p class="menu-desc">Create, edit, and publish articles for the public research page. Upload main image, content, and gallery.</p>
             </a>
             
          </div>
        </div>
      </div>

      <!-- LATEST PRODUCTS -->
      <div class="section">
        <div class="section-head">Latest Products</div>
        <div class="section-body">
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Thumb</th>
                  <th>Name</th>
                  <th>Slug</th>
                  <th>Status</th>
                  <th>Created</th>
                </tr>
              </thead>
              <tbody>
                <?php if (!$recentProducts): ?>
                  <tr><td colspan="5">No products yet.</td></tr>
                <?php else: ?>
                  <?php foreach ($recentProducts as $item): ?>
                    <tr>
                      <td><img class="thumb-mini" src="../<?= htmlspecialchars($item['thumbnail']) ?>" alt="<?= htmlspecialchars($item['name']) ?>"></td>
                      <td><?= htmlspecialchars($item['name']) ?></td>
                      <td><?= htmlspecialchars($item['slug']) ?></td>
                      <td>
                        <span class="status <?= (int) $item['is_active'] === 1 ? 'live' : '' ?>">
                          <?= (int) $item['is_active'] === 1 ? 'Active' : 'Draft' ?>
                        </span>
                      </td>
                      <td><?= htmlspecialchars((string) $item['created_at']) ?></td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <!-- WAITING PAYMENT REVIEW -->
      <div class="section">
        <div class="section-head">
          <span>Waiting Payment Review</span>
          <a href="dashboard-orders.php" class="mini-link">View all</a>
        </div>
        <div class="section-body">
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Order</th>
                  <th>Customer</th>
                  <th>Total</th>
                  <th>Payment</th>
                  <th>Created</th>
                </tr>
              </thead>
              <tbody>
                <?php if (!$recentPendingOrders): ?>
                  <tr><td colspan="5">No pending payment review.</td></tr>
                <?php else: ?>
                  <?php foreach ($recentPendingOrders as $order): ?>
                    <tr>
                      <td>
                        <a href="order-detail.php?id=<?= (int) $order['id'] ?>">
                          <?= htmlspecialchars($order['order_number']) ?>
                        </a>
                      </td>
                      <td>
                        <?= htmlspecialchars($order['full_name']) ?><br>
                        <span style="color:#888; font-size:12px;"><?= htmlspecialchars($order['email']) ?></span>
                      </td>
                      <td><?= htmlspecialchars(formatDashboardMoney($order['currency'], (float) $order['grand_total'])) ?></td>
                      <td>
                        <span class="status <?= paymentBadgeClass($order['payment_status']) ?>">
                          <?= htmlspecialchars($order['payment_status']) ?>
                        </span>
                      </td>
                      <td><?= htmlspecialchars((string) $order['created_at']) ?></td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <!-- APPROVED ORDERS -->
      <div class="section">
        <div class="section-head">
          <span>Approved Orders</span>
          <a href="dashboard-orders.php?status=paid" class="mini-link">View all</a>
        </div>
        <div class="section-body">
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Order</th>
                  <th>Customer</th>
                  <th>Total</th>
                  <th>Fulfillment</th>
                  <th>Approved</th>
                </tr>
              </thead>
              <tbody>
                <?php if (!$recentApprovedOrders): ?>
                  <tr><td colspan="5">No approved orders yet.</td></tr>
                <?php else: ?>
                  <?php foreach ($recentApprovedOrders as $order): ?>
                    <tr>
                      <td>
                        <a href="order-detail.php?id=<?= (int) $order['id'] ?>">
                          <?= htmlspecialchars($order['order_number']) ?>
                        </a>
                      </td>
                      <td>
                        <?= htmlspecialchars($order['full_name']) ?><br>
                        <span style="color:#888; font-size:12px;"><?= htmlspecialchars($order['email']) ?></span>
                      </td>
                      <td><?= htmlspecialchars(formatDashboardMoney($order['currency'], (float) $order['grand_total'])) ?></td>
                      <td>
                        <span class="status">
                          <?= htmlspecialchars($order['fulfillment_status']) ?>
                        </span>
                      </td>
                      <td><?= htmlspecialchars((string) ($order['payment_verified_at'] ?: $order['created_at'])) ?></td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>

    </section>
  </main>

</body>
</html>

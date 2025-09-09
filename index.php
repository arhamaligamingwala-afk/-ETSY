<?php
// index.php - All-in-one polished Etsy-like marketplace
// Database credentials (as provided)
$db_host = 'localhost';
$db_name = 'dbt5byegolvscw';
$db_user = 'ui2l7qdzubiqm';
$db_pass = 'da0yqxeahvvr';

session_start();
date_default_timezone_set('UTC');

// --- Database connection ---
try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
} catch (Exception $e) {
    die("<h2>DB connection failed</h2><pre>" . htmlspecialchars($e->getMessage()) . "</pre>");
}

// --- Create tables if not exist ---
$pdo->exec("
CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120),
  email VARCHAR(200) UNIQUE,
  password VARCHAR(255),
  is_seller TINYINT(1) DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS products (
  id INT AUTO_INCREMENT PRIMARY KEY,
  seller_id INT,
  title VARCHAR(255),
  description TEXT,
  price DECIMAL(10,2),
  inventory INT,
  category VARCHAR(100),
  type VARCHAR(50),
  rating FLOAT DEFAULT 0,
  rating_count INT DEFAULT 0,
  image LONGTEXT,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (seller_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS orders (
  id INT AUTO_INCREMENT PRIMARY KEY,
  buyer_id INT,
  items TEXT,
  total DECIMAL(10,2),
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (buyer_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
");

// --- Helper functions ---
function current_user() {
    if (!empty($_SESSION['user_id'])) {
        global $pdo;
        $stmt = $pdo->prepare("SELECT id, name, email, is_seller FROM users WHERE id = ?");
        $stmt->execute([$_SESSION['user_id']]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    return null;
}
function datauri_from_upload($file) {
    if (empty($file['tmp_name'])) return null;
    $data = file_get_contents($file['tmp_name']);
    $mime = mime_content_type($file['tmp_name']) ?: 'image/jpeg';
    return 'data:' . $mime . ';base64,' . base64_encode($data);
}
function placeholder_img($text = "Sample", $bg = "#C48DFF", $w=800,$h=600) {
    $svg = "<svg xmlns='http://www.w3.org/2000/svg' width='$w' height='$h'><rect width='100%' height='100%' fill='$bg'/><text x='50%' y='50%' font-family='Arial' font-size='36' fill='#fff' dominant-baseline='middle' text-anchor='middle'>$text</text></svg>";
    return 'data:image/svg+xml;base64,' . base64_encode($svg);
}
function h($s){ return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

// --- Seed initial sample data (if no products) ---
$prodCount = $pdo->query("SELECT COUNT(*) FROM products")->fetchColumn();
if ($prodCount == 0) {
    $stmt = $pdo->prepare("SELECT id FROM users LIMIT 1");
    $stmt->execute();
    $seller = $stmt->fetchColumn();
    if (!$seller) {
        $hash = password_hash('sellerpass', PASSWORD_DEFAULT);
        $pdo->prepare("INSERT INTO users (name,email,password,is_seller) VALUES (?, ?, ?, 1)")->execute(['Sample Seller','seller@example.com',$hash]);
        $seller = $pdo->lastInsertId();
    }
    $samples = [
        ['Handmade Ceramic Mug','Hand-thrown ceramic mug with glossy glaze. Dishwasher-safe.','Home Decor','handmade',24.00,12,placeholder_img('Ceramic Mug','#7DD3FC')],
        ['Vintage Brass Necklace','One-of-a-kind brass necklace from 1980s.','Jewelry','vintage',58.50,3,placeholder_img('Brass Necklace','#FFD08A')],
        ['Printable Botanical Art (Digital)','High-res printable poster, 300 DPI, instant download.','Digital Products','digital',6.00,999,placeholder_img('Botanical Art','#BFA2FF')],
    ];
    $ins = $pdo->prepare("INSERT INTO products (seller_id,title,description,price,inventory,category,type,image) VALUES (?,?,?,?,?,?,?,?)");
    foreach ($samples as $s) $ins->execute([$seller,$s[0],$s[1],$s[4],$s[5],$s[2],$s[3],$s[6]]);
}

// --- Routing / actions ---
$action = $_REQUEST['action'] ?? 'home';
$error = '';
$success = '';

// Signup
if ($action === 'signup' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $is_seller = isset($_POST['is_seller']) ? 1 : 0;
    if (!$name || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 6) {
        $error = "Please fill name, valid email and password (>=6 chars).";
    } else {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        try {
            $stmt = $pdo->prepare("INSERT INTO users (name,email,password,is_seller) VALUES (?,?,?,?)");
            $stmt->execute([$name,$email,$hash,$is_seller]);
            $_SESSION['user_id'] = $pdo->lastInsertId();
            header('Location: index.php'); exit;
        } catch (Exception $e) {
            $error = "Signup failed: " . $e->getMessage();
        }
    }
}

// Login
if ($action === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    if ($email && $password) {
        $stmt = $pdo->prepare("SELECT id,password FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $u = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($u && password_verify($password, $u['password'])) {
            $_SESSION['user_id'] = $u['id'];
            header('Location: index.php'); exit;
        } else {
            $error = "Invalid email or password.";
        }
    } else $error = "Email and password required.";
}

// Logout
if ($action === 'logout') {
    session_destroy();
    session_start();
    header('Location: index.php'); exit;
}

// Add product (seller)
if ($action === 'add_product' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = current_user();
    if (!$user || !$user['is_seller']) { $error = "Only sellers can add products."; }
    else {
        $title = trim($_POST['title'] ?? '');
        $desc = trim($_POST['description'] ?? '');
        $price = floatval($_POST['price'] ?? 0);
        $inventory = intval($_POST['inventory'] ?? 0);
        $category = trim($_POST['category'] ?? 'Handmade');
        $type = trim($_POST['type'] ?? 'handmade');
        $image = datauri_from_upload($_FILES['image']) ?: ($_POST['image_data'] ?? null);
        if (!$title || !$price) $error = "Title and price are required.";
        else {
            $stmt = $pdo->prepare("INSERT INTO products (seller_id,title,description,price,inventory,category,type,image) VALUES (?,?,?,?,?,?,?,?)");
            $stmt->execute([$user['id'],$title,$desc,$price,$inventory,$category,$type,$image]);
            $success = "Product added successfully.";
            header('Location: index.php?action=manage_products'); exit;
        }
    }
}

// Edit product (seller)
if ($action === 'edit_product' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = current_user();
    if (!$user || !$user['is_seller']) { $error = "Only sellers can edit products."; }
    else {
        $pid = intval($_POST['product_id'] ?? 0);
        $title = trim($_POST['title'] ?? '');
        $desc = trim($_POST['description'] ?? '');
        $price = floatval($_POST['price'] ?? 0);
        $inventory = intval($_POST['inventory'] ?? 0);
        $category = trim($_POST['category'] ?? 'Handmade');
        $type = trim($_POST['type'] ?? 'handmade');
        $image = datauri_from_upload($_FILES['image']) ?: ($_POST['image_data'] ?? null);
        if (!$title || !$price) $error = "Title and price required.";
        else {
            if ($image) {
                $stmt = $pdo->prepare("UPDATE products SET title=?,description=?,price=?,inventory=?,category=?,type=?,image=? WHERE id=? AND seller_id=?");
                $stmt->execute([$title,$desc,$price,$inventory,$category,$type,$image,$pid,$user['id']]);
            } else {
                $stmt = $pdo->prepare("UPDATE products SET title=?,description=?,price=?,inventory=?,category=?,type=? WHERE id=? AND seller_id=?");
                $stmt->execute([$title,$desc,$price,$inventory,$category,$type,$pid,$user['id']]);
            }
            $success = "Product updated.";
            header('Location: index.php?action=manage_products'); exit;
        }
    }
}

// Delete product
if ($action === 'delete_product' && isset($_GET['id'])) {
    $user = current_user();
    if ($user && $user['is_seller']) {
        $pid = intval($_GET['id']);
        $stmt = $pdo->prepare("DELETE FROM products WHERE id=? AND seller_id=?");
        $stmt->execute([$pid,$user['id']]);
    }
    header('Location: index.php?action=manage_products'); exit;
}

// Add to cart
if ($action === 'add_to_cart' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $pid = intval($_POST['product_id'] ?? 0);
    $qty = max(1,intval($_POST['qty'] ?? 1));
    $stmt = $pdo->prepare("SELECT id,title,price,inventory,image FROM products WHERE id = ?");
    $stmt->execute([$pid]);
    $prod = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($prod) {
        if ($qty > $prod['inventory']) $qty = $prod['inventory'];
        if (!isset($_SESSION['cart'])) $_SESSION['cart'] = [];
        $found = false;
        foreach ($_SESSION['cart'] as &$it) {
            if ($it['product_id'] == $pid) { $it['qty'] = min($prod['inventory'], $it['qty'] + $qty); $found=true; break; }
        }
        if (!$found) $_SESSION['cart'][] = ['product_id'=>$prod['id'],'title'=>$prod['title'],'price'=>$prod['price'],'qty'=>$qty,'image'=>$prod['image']];
    }
    header('Location: ' . ($_POST['return'] ?? 'index.php')); exit;
}

// Update cart
if ($action === 'update_cart' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($_POST['qty'] as $idx => $q) {
        $q = max(0,intval($q));
        if ($q == 0) unset($_SESSION['cart'][$idx]);
        else $_SESSION['cart'][$idx]['qty'] = $q;
    }
    $_SESSION['cart'] = array_values($_SESSION['cart'] ?? []);
    header('Location: index.php?action=cart'); exit;
}

// Checkout (dummy)
if ($action === 'checkout' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = current_user();
    if (!$user) { $error = "Please login to checkout."; }
    elseif (empty($_SESSION['cart'])) { $error = "Cart is empty."; }
    else {
        $cart = $_SESSION['cart'];
        $total = 0;
        foreach ($cart as $it) {
            $stmt = $pdo->prepare("SELECT inventory, title FROM products WHERE id = ?");
            $stmt->execute([$it['product_id']]);
            $p = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$p) { $error = "Product not found: " . h($it['title']); break; }
            if ($it['qty'] > $p['inventory']) { $error = "Not enough inventory for " . h($p['title']); break; }
            $total += $it['price'] * $it['qty'];
        }
        if (!$error) {
            $pdo->beginTransaction();
            try {
                $items_json = json_encode($cart);
                $stmt = $pdo->prepare("INSERT INTO orders (buyer_id, items, total) VALUES (?, ?, ?)");
                $stmt->execute([$user['id'], $items_json, $total]);
                foreach ($cart as $it) {
                    $stmt = $pdo->prepare("UPDATE products SET inventory = inventory - ? WHERE id = ?");
                    $stmt->execute([$it['qty'], $it['product_id']]);
                }
                $pdo->commit();
                unset($_SESSION['cart']);
                $success = "Order placed (dummy payment). Total: $" . number_format($total,2);
                header('Location: index.php?action=orders'); exit;
            } catch (Exception $e) {
                $pdo->rollBack();
                $error = "Checkout failed: " . $e->getMessage();
            }
        }
    }
}

// Quick product view (modal)
if ($action === 'quick_view' && isset($_GET['id'])) {
    $pid = intval($_GET['id']);
    $stmt = $pdo->prepare("SELECT p.*, u.name AS seller_name FROM products p LEFT JOIN users u ON p.seller_id = u.id WHERE p.id = ?");
    $stmt->execute([$pid]);
    $quick = $stmt->fetch(PDO::FETCH_ASSOC);
}

// Search & list
$search = trim($_GET['q'] ?? '');
$categoryFilter = trim($_GET['category'] ?? '');
$typeFilter = trim($_GET['type'] ?? '');
$minPrice = isset($_GET['min_price']) && $_GET['min_price'] !== '' ? floatval($_GET['min_price']) : null;
$maxPrice = isset($_GET['max_price']) && $_GET['max_price'] !== '' ? floatval($_GET['max_price']) : null;
$sort = $_GET['sort'] ?? 'newest';

$where = []; $params = [];
if ($search) { $where[] = "(title LIKE ? OR description LIKE ?)"; $params[] = "%$search%"; $params[] = "%$search%"; }
if ($categoryFilter) { $where[] = "category = ?"; $params[] = $categoryFilter; }
if ($typeFilter) { $where[] = "type = ?"; $params[] = $typeFilter; }
if ($minPrice !== null) { $where[] = "price >= ?"; $params[] = $minPrice; }
if ($maxPrice !== null) { $where[] = "price <= ?"; $params[] = $maxPrice; }
$where_sql = $where ? "WHERE " . implode(" AND ", $where) : "";
$order_sql = $sort === 'price_asc' ? "ORDER BY price ASC" : ($sort === 'price_desc' ? "ORDER BY price DESC" : "ORDER BY created_at DESC");
$stmt = $pdo->prepare("SELECT SQL_CALC_FOUND_ROWS * FROM products $where_sql $order_sql LIMIT 200");
$stmt->execute($params);
$products = $stmt->fetchAll(PDO::FETCH_ASSOC);
$cats = $pdo->query("SELECT DISTINCT category FROM products ORDER BY category")->fetchAll(PDO::FETCH_COLUMN);
$trending = $pdo->query("SELECT * FROM products ORDER BY (rating * COALESCE(rating_count,0)) DESC LIMIT 4")->fetchAll(PDO::FETCH_ASSOC);

// Seller manage products
$manage_products = [];
if (current_user() && current_user()['is_seller']) {
    $stmt = $pdo->prepare("SELECT * FROM products WHERE seller_id = ? ORDER BY created_at DESC");
    $stmt->execute([current_user()['id']]);
    $manage_products = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// User orders
$my_orders = [];
if (current_user()) {
    $stmt = $pdo->prepare("SELECT * FROM orders WHERE buyer_id = ? ORDER BY created_at DESC");
    $stmt->execute([current_user()['id']]);
    $my_orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// --- HTML UI ---
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>MiniCraft Market — Handmade · Vintage · Digital</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <style>
    /* Modern polished UI (single-file CSS) */
    :root{
      --bg:#fbfbfd;--card:#ffffff;--muted:#6b7280;--accent:#FF6F61;--accent-2:#FF8A74;--radius:14px;--shadow:0 10px 30px rgba(16,24,40,0.08);
      --glass:linear-gradient(180deg, rgba(255,255,255,0.7), rgba(255,255,255,0.65));
    }
    *{box-sizing:border-box}
    body{font-family:Inter,ui-sans-serif,system-ui,-apple-system,Segoe UI,Roboto,'Helvetica Neue',Arial,sans-serif;background:var(--bg);color:#0f172a;margin:0}
    .wrap{max-width:1180px;margin:30px auto;padding:18px}
    header.top{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:18px}
    .brand{display:flex;gap:12px;align-items:center}
    .logo{width:56px;height:56px;border-radius:12px;background:linear-gradient(135deg,var(--accent),var(--accent-2));display:flex;align-items:center;justify-content:center;color:white;font-weight:800;font-size:18px}
    .brand h1{font-size:20px;margin:0}
    .searchbar{flex:1;margin:0 16px;display:flex;gap:8px}
    .searchbox{flex:1;padding:12px;border-radius:12px;border:1px solid #eef2f7;background:var(--card)}
    .select{padding:12px;border-radius:12px;border:1px solid #eef2f7;background:var(--card)}
    .btn{background:var(--accent);color:#fff;padding:10px 14px;border-radius:12px;border:0;cursor:pointer;font-weight:700}
    .nav{display:flex;gap:8px;align-items:center}
    .nav a{color:#0f172a;padding:8px;border-radius:10px;text-decoration:none}
    .card{background:var(--card);border-radius:var(--radius);box-shadow:var(--shadow);padding:18px}
    .layout{display:flex;gap:18px}
    .main{flex:1}
    .aside{width:280px}
    .grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:16px}
    .product{border-radius:12px;overflow:hidden;background:linear-gradient(180deg,#fff,#fff);display:flex;flex-direction:column;box-shadow:0 2px 10px rgba(0,0,0,.04)}
    .product .img{height:190px;background:#eee;display:flex;align-items:center;justify-content:center}
    .product img{width:100%;height:100%;object-fit:cover}
    .meta{padding:12px;display:flex;flex-direction:column;gap:8px}
    .title{font-weight:700}
    .small{font-size:13px;color:var(--muted)}
    .row{display:flex;gap:8px;align-items:center}
    .badge{background:#f1f5f9;padding:6px 8px;border-radius:999px;font-size:12px;color:#0f172a}
    .price{font-weight:800;color:var(--accent)}
    .actions{display:flex;gap:8px;margin-top:8px}
    .link{background:transparent;border:0;color:var(--accent);cursor:pointer;padding:8px;border-radius:10px}
    .sidebar-item{margin-bottom:12px}
    footer{margin-top:30px;text-align:center;color:var(--muted);font-size:14px}
    .table{width:100%;border-collapse:collapse}
    .table th,.table td{padding:10px;border-bottom:1px solid #f3f4f6;text-align:left}
    form .field{margin-bottom:12px}
    input[type="file"]{padding:6px}
    @media(max-width:980px){.layout{flex-direction:column}.aside{width:100%}.searchbar{margin:12px 0}}
    /* modal */
    .modal-back{position:fixed;inset:0;background:rgba(2,6,23,0.6);display:none;align-items:center;justify-content:center;padding:20px;z-index:999}
    .modal{width:920px;max-width:100%;max-height:90vh;overflow:auto;border-radius:12px;background:var(--card);padding:16px}
    .close{background:#f8fafc;border:0;padding:8px;border-radius:8px;cursor:pointer}
  </style>
</head>
<body>
<div class="wrap">
  <header class="top">
    <div class="brand">
      <div class="logo">MC</div>
      <div>
        <h1>MiniCraft Market</h1>
        <div style="font-size:13px;color:var(--muted)">Handmade · Vintage · Digital — Demo marketplace</div>
      </div>
    </div>

    <form class="searchbar card" method="get" action="index.php" style="align-items:center">
      <input type="hidden" name="action" value="">
      <input class="searchbox" name="q" placeholder="Search for mugs, prints, jewelry..." value="<?=h($search)?>">
      <select class="select" name="type" onchange="this.form.submit()">
        <option value="">All types</option>
        <option value="handmade" <?= $typeFilter==='handmade'?'selected':'' ?>>Handmade</option>
        <option value="vintage" <?= $typeFilter==='vintage'?'selected':'' ?>>Vintage</option>
        <option value="digital" <?= $typeFilter==='digital'?'selected':'' ?>>Digital</option>
      </select>
      <button class="btn">Search</button>
    </form>

    <nav class="nav">
      <a href="index.php?action=cart">Cart (<?=count($_SESSION['cart']??[])?>)</a>
      <?php if (current_user()): $u = current_user(); ?>
        <a href="index.php?action=profile"><?=h($u['name'])?></a>
        <?php if ($u['is_seller']): ?><a href="index.php?action=manage_products">Seller Dashboard</a><?php endif; ?>
        <a href="index.php?action=logout">Logout</a>
      <?php else: ?>
        <a href="index.php?action=login_form">Login</a>
        <a href="index.php?action=signup_form">Sign up</a>
      <?php endif; ?>
    </nav>
  </header>

  <?php if ($error): ?><div class="card" style="background:#fee2e2;color:#7a1f1f;margin-bottom:12px"><?=h($error)?></div><?php endif; ?>
  <?php if ($success): ?><div class="card" style="background:#ecfdf5;color:#065f46;margin-bottom:12px"><?=h($success)?></div><?php endif; ?>

  <?php if ($action === 'signup_form'): ?>
    <div class="card">
      <h2>Create an account</h2>
      <form method="post" action="index.php?action=signup">
        <div class="field"><label>Name</label><input class="input" name="name" required></div>
        <div class="field"><label>Email</label><input class="input" name="email" type="email" required></div>
        <div class="field"><label>Password (min 6 chars)</label><input class="input" name="password" type="password" required></div>
        <div class="field"><label><input type="checkbox" name="is_seller"> Register as a seller</label></div>
        <div class="row"><button class="btn" type="submit">Sign up</button><a href="index.php" class="link">Cancel</a></div>
      </form>
    </div>

  <?php elseif ($action === 'login_form'): ?>
    <div class="card">
      <h2>Login</h2>
      <form method="post" action="index.php?action=login">
        <div class="field"><label>Email</label><input class="input" name="email" type="email" required></div>
        <div class="field"><label>Password</label><input class="input" name="password" type="password" required></div>
        <div class="row"><button class="btn" type="submit">Login</button><a href="index.php" class="link">Cancel</a></div>
      </form>
    </div>

  <?php elseif ($action === 'profile' && current_user()): $user = current_user(); ?>
    <div class="layout">
      <div class="main">
        <div class="card">
          <h2>Profile</h2>
          <div style="display:flex;gap:18px;align-items:center">
            <div style="width:86px;height:86px;border-radius:12px;background:linear-gradient(135deg,var(--accent),var(--accent-2));display:flex;align-items:center;justify-content:center;color:white;font-size:28px;font-weight:700"><?=strtoupper(substr($user['name'],0,1))?></div>
            <div>
              <div style="font-weight:700;font-size:18px"><?=h($user['name'])?></div>
              <div class="small"><?=h($user['email'])?></div>
              <div class="small">Role: <?= $user['is_seller'] ? 'Seller' : 'Buyer' ?></div>
            </div>
          </div>
        </div>

        <div class="card" style="margin-top:16px">
          <h3>Your Orders</h3>
          <?php if ($my_orders): ?>
            <table class="table">
              <thead><tr><th>Order</th><th>Date</th><th>Total</th></tr></thead>
              <tbody>
              <?php foreach ($my_orders as $o): ?>
                <tr>
                  <td>#<?=h($o['id'])?></td>
                  <td><?=h($o['created_at'])?></td>
                  <td>$<?=number_format($o['total'],2)?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          <?php else: ?>
            <div class="small">No orders yet.</div>
          <?php endif; ?>
        </div>
      </div>

      <aside class="aside">
        <div class="card">
          <h4>Account</h4>
          <div class="small">Manage your profile and view orders. Sellers can manage products from the dashboard.</div>
        </div>
      </aside>
    </div>

  <?php elseif ($action === 'manage_products' && current_user() && current_user()['is_seller']): $user = current_user(); ?>
    <div class="layout">
      <div class="main">
        <div class="card">
          <div style="display:flex;justify-content:space-between;align-items:center">
            <h2>Your Shop</h2>
            <a class="btn" href="index.php?action=add_product_form">+ New product</a>
          </div>
          <?php if ($manage_products): ?>
            <table class="table" style="margin-top:12px">
              <thead><tr><th>Title</th><th>Price</th><th>Inventory</th><th>Actions</th></tr></thead>
              <tbody>
                <?php foreach ($manage_products as $p): ?>
                  <tr>
                    <td><?=h($p['title'])?></td>
                    <td>$<?=number_format($p['price'],2)?></td>
                    <td><?=intval($p['inventory'])?></td>
                    <td style="text-align:right">
                      <a class="link" href="index.php?action=edit_product_form&id=<?=$p['id']?>">Edit</a>
                      <a class="link" href="index.php?action=delete_product&id=<?=$p['id']?>" onclick="return confirm('Delete this product?')">Delete</a>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          <?php else: ?>
            <div class="small">No products yet. Add your first product now.</div>
          <?php endif; ?>
        </div>
      </div>

      <aside class="aside">
        <div class="card">
          <h4>Seller Tips</h4>
          <div class="small">Use clear photos, detailed descriptions, and keep inventory accurate. Digital items can have high inventory counts.</div>
        </div>
      </aside>
    </div>

  <?php elseif ($action === 'add_product_form' && current_user() && current_user()['is_seller']): ?>
    <div class="card">
      <h2>Add Product</h2>
      <form method="post" action="index.php?action=add_product" enctype="multipart/form-data">
        <div class="field"><label>Title</label><input class="input" name="title" required></div>
        <div class="field"><label>Description</label><textarea class="input" name="description" required></textarea></div>
        <div style="display:flex;gap:12px">
          <div style="flex:1"><label>Price (USD)</label><input class="input" name="price" type="number" step="0.01" required></div>
          <div style="width:150px"><label>Inventory</label><input class="input" name="inventory" type="number" value="1" required></div>
        </div>
        <div style="display:flex;gap:12px;margin-top:8px">
          <div style="flex:1"><label>Category</label><input class="input" name="category" value="Handmade"></div>
          <div style="width:180px"><label>Type</label>
            <select class="input" name="type">
              <option value="handmade">Handmade</option>
              <option value="vintage">Vintage</option>
              <option value="digital">Digital</option>
            </select>
          </div>
        </div>
        <div class="field"><label>Image (optional)</label><input type="file" name="image" accept="image/*"></div>
        <div class="row"><button class="btn" type="submit">Add product</button><a class="link" href="index.php?action=manage_products">Cancel</a></div>
      </form>
    </div>

  <?php elseif ($action === 'edit_product_form' && current_user() && current_user()['is_seller'] && isset($_GET['id'])):
    $pid = intval($_GET['id']);
    $stmt = $pdo->prepare("SELECT * FROM products WHERE id = ? AND seller_id = ?");
    $stmt->execute([$pid, current_user()['id']]);
    $prod = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$prod) { echo "<div class='card'>Product not found.</div>"; } else {
  ?>
    <div class="card">
      <h2>Edit Product</h2>
      <form method="post" action="index.php?action=edit_product" enctype="multipart/form-data">
        <input type="hidden" name="product_id" value="<?=$prod['id']?>">
        <div class="field"><label>Title</label><input class="input" name="title" value="<?=h($prod['title'])?>" required></div>
        <div class="field"><label>Description</label><textarea class="input" name="description" required><?=h($prod['description'])?></textarea></div>
        <div style="display:flex;gap:12px">
          <div style="flex:1"><label>Price (USD)</label><input class="input" name="price" type="number" step="0.01" value="<?=h($prod['price'])?>" required></div>
          <div style="width:150px"><label>Inventory</label><input class="input" name="inventory" type="number" value="<?=h($prod['inventory'])?>" required></div>
        </div>
        <div style="display:flex;gap:12px;margin-top:8px">
          <div style="flex:1"><label>Category</label><input class="input" name="category" value="<?=h($prod['category'])?>"></div>
          <div style="width:180px"><label>Type</label>
            <select class="input" name="type">
              <option value="handmade" <?= $prod['type']==='handmade'?'selected':'' ?>>Handmade</option>
              <option value="vintage" <?= $prod['type']==='vintage'?'selected':'' ?>>Vintage</option>
              <option value="digital" <?= $prod['type']==='digital'?'selected':'' ?>>Digital</option>
            </select>
          </div>
        </div>
        <div class="field"><label>Replace image (optional)</label><input type="file" name="image" accept="image/*"></div>
        <?php if ($prod['image']): ?><div class="field"><label>Current image</label><img src="<?=h($prod['image'])?>" style="max-width:240px;border-radius:8px"></div><?php endif; ?>
        <div class="row"><button class="btn" type="submit">Save changes</button><a class="link" href="index.php?action=manage_products">Cancel</a></div>
      </form>
    </div>
  <?php } ?>

  <?php elseif ($action === 'cart'): ?>
    <div class="card">
      <h2>Your cart</h2>
      <?php $cart = $_SESSION['cart'] ?? []; if (empty($cart)): ?>
        <div class="small">Your cart is empty. Browse products to add items.</div>
      <?php else: ?>
        <form method="post" action="index.php?action=update_cart">
          <table class="table">
            <thead><tr><th></th><th>Item</th><th>Price</th><th>Qty</th><th>Subtotal</th></tr></thead>
            <tbody>
              <?php $total = 0; foreach ($cart as $i => $it): $sub = $it['price']*$it['qty']; $total += $sub; ?>
                <tr>
                  <td style="width:80px"><img src="<?=h($it['image'])?>" style="height:56px;width:80px;object-fit:cover;border-radius:8px"></td>
                  <td><?=h($it['title'])?></td>
                  <td>$<?=number_format($it['price'],2)?></td>
                  <td><input style="width:72px;padding:6px;border-radius:8px" type="number" name="qty[<?=$i?>]" value="<?=$it['qty']?>" min="0"></td>
                  <td>$<?=number_format($sub,2)?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
          <div style="text-align:right;margin-top:12px;font-weight:700">Total: $<?=number_format($total,2)?></div>
          <div class="actions" style="margin-top:12px">
            <button class="btn" type="submit">Update cart</button>
            <a class="btn" href="index.php" style="background:#6b7280">Continue shopping</a>
            <a class="btn" href="index.php?action=checkout_form" style="background:#0ea5a4">Proceed to checkout</a>
          </div>
        </form>
      <?php endif; ?>
    </div>

  <?php elseif ($action === 'checkout_form'): ?>
    <div class="card">
      <h2>Checkout (dummy)</h2>
      <form method="post" action="index.php?action=checkout">
        <div class="field"><label>Full name</label><input class="input" name="fullname" required></div>
        <div class="field"><label>Shipping address</label><textarea class="input" name="address"></textarea></div>
        <div class="field"><label>Card number (dummy)</label><input class="input" name="cardnumber"></div>
        <div class="row"><button class="btn" type="submit">Pay (dummy)</button><a class="link" href="index.php?action=cart">Back to cart</a></div>
      </form>
    </div>

  <?php elseif ($action === 'orders' && current_user()): ?>
    <div class="card">
      <h2>Your Orders</h2>
      <?php if ($my_orders): ?>
        <table class="table">
          <thead><tr><th>Order</th><th>Date</th><th>Total</th><th>Items</th></tr></thead>
          <tbody>
            <?php foreach ($my_orders as $o): $items = json_decode($o['items'], true); ?>
              <tr>
                <td>#<?=h($o['id'])?></td>
                <td><?=h($o['created_at'])?></td>
                <td>$<?=number_format($o['total'],2)?></td>
                <td>
                  <?php foreach ($items as $it): ?>
                    <div class="small"><?=h($it['qty'])?> × <?=h($it['title'])?></div>
                  <?php endforeach; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php else: ?>
        <div class="small">No orders yet.</div>
      <?php endif; ?>
    </div>

  <?php else: // default: home / product listing ?>
    <div class="layout">
      <div class="main">
        <div class="card">
          <div style="display:flex;justify-content:space-between;align-items:center">
            <div>
              <h2 style="margin:0">Featured & Trending</h2>
              <div class="small">Curated picks and trending items</div>
            </div>
            <div class="small">Results: <?=count($products)?></div>
          </div>
          <div style="display:flex;gap:12px;margin-top:12px;flex-wrap:wrap">
            <?php foreach ($trending as $t): ?>
              <div style="min-width:180px;flex:1" class="card" >
                <img src="<?=h($t['image'])?>" style="width:100%;height:110px;object-fit:cover;border-radius:8px">
                <div style="margin-top:8px;font-weight:700"><?=h($t['title'])?></div>
                <div class="small"><?=h($t['category'])?> • $<?=number_format($t['price'],2)?></div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="card" style="margin-top:16px">
          <div style="display:flex;justify-content:space-between;align-items:center">
            <div><h2 style="margin:0">Products</h2><div class="small">Browse items</div></div>
            <div style="display:flex;gap:8px;align-items:center">
              <form method="get" style="display:flex;gap:8px;align-items:center">
                <input type="hidden" name="action" value="">
                <label class="small">Category</label>
                <select class="select" name="category" onchange="this.form.submit()">
                  <option value="">All</option>
                  <?php foreach ($cats as $c): ?><option value="<?=h($c)?>" <?= $categoryFilter===$c ? 'selected' : '' ?>><?=h($c)?></option><?php endforeach; ?>
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                  <option value="newest" <?= $sort==='newest'?'selected':'' ?>>Newest</option>
                  <option value="price_asc" <?= $sort==='price_asc'?'selected':'' ?>>Price ↑</option>
                  <option value="price_desc" <?= $sort==='price_desc'?'selected':'' ?>>Price ↓</option>
                </select>
              </form>
            </div>
          </div>

          <div class="grid" style="margin-top:14px">
            <?php if ($products): foreach ($products as $p): ?>
              <div class="product">
                <div class="img">
                  <img src="<?=h($p['image'] ?: placeholder_img($p['title']))?>" alt="<?=h($p['title'])?>">
                </div>
                <div class="meta">
                  <div style="display:flex;justify-content:space-between;align-items:center">
                    <div class="title"><?=h($p['title'])?></div>
                    <div class="badge"><?=h($p['type'])?></div>
                  </div>
                  <div class="small"><?=h($p['category'])?></div>
                  <div style="display:flex;justify-content:space-between;align-items:center">
                    <div class="price">$<?=number_format($p['price'],2)?></div>
                    <div class="small"><?=intval($p['inventory'])?> left</div>
                  </div>
                  <div class="actions">
                    <form method="post" action="index.php?action=add_to_cart" style="display:flex;gap:8px;align-items:center;margin:0">
                      <input type="hidden" name="product_id" value="<?=$p['id']?>">
                      <input type="hidden" name="return" value="index.php">
                      <input type="number" name="qty" value="1" min="1" max="<?=intval($p['inventory'])?>" style="width:70px;padding:8px;border-radius:10px;border:1px solid #eef2f7">
                      <button class="btn" type="submit">Add</button>
                    </form>
                    <button class="link" onclick="openQuick(<?=json_encode($p['id'])?>)">View</button>
                  </div>
                </div>
              </div>
            <?php endforeach; else: ?>
              <div class="small">No products found — try changing filters or search terms.</div>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <aside class="aside">
        <div class="card sidebar-item">
          <h4>Filters</h4>
          <form method="get">
            <input type="hidden" name="action" value="">
            <div class="field"><label>Min price</label><input class="input" name="min_price" type="number" step="0.01" value="<?=h($minPrice)?>"></div>
            <div class="field"><label>Max price</label><input class="input" name="max_price" type="number" step="0.01" value="<?=h($maxPrice)?>"></div>
            <div class="row"><button class="btn" type="submit">Apply</button><a class="link" href="index.php">Reset</a></div>
          </form>
        </div>

        <div class="card sidebar-item">
          <h4>Categories</h4>
          <ul style="list-style:none;padding-left:0">
            <?php foreach ($cats as $c): ?>
              <li style="margin-bottom:8px"><a href="index.php?category=<?=urlencode($c)?>"><?=h($c)?></a></li>
            <?php endforeach; ?>
          </ul>
        </div>

        <div class="card sidebar-item">
          <h4>About</h4>
          <div class="small">Demo marketplace — all payments are dummy. Images are stored inline for convenience.</div>
        </div>
      </aside>
    </div>

  <?php endif; ?>

  <footer>
    <div class="small" style="text-align:center;color:var(--muted);margin-top:28px">MiniCraft Market — Demo. Not for production use.</div>
  </footer>
</div>

<!-- Quick product modal (loaded via inline PHP quick var) -->
<div id="quickModal" class="modal-back" onclick="closeQuick(event)">
  <div class="modal card" role="dialog" aria-modal="true">
    <div style="display:flex;justify-content:space-between;align-items:center">
      <div><h3 id="qTitle"></h3><div class="small" id="qCategory"></div></div>
      <div><button class="close" onclick="closeQuick(event)">Close</button></div>
    </div>
    <div style="display:flex;gap:12px;margin-top:12px;flex-wrap:wrap">
      <div style="flex:1;min-width:240px"><img id="qImage" src="" style="width:100%;height:320px;object-fit:cover;border-radius:8px"></div>
      <div style="width:360px">
        <div class="price" id="qPrice"></div>
        <div class="small" id="qInventory" style="margin-top:6px"></div>
        <div style="margin-top:12px" id="qDescription"></div>
        <form method="post" action="index.php?action=add_to_cart" style="margin-top:12px">
          <input type="hidden" name="product_id" id="qProductId">
          <input type="number" name="qty" value="1" min="1" style="width:80px;padding:8px;border-radius:8px;border:1px solid #eef2f7">
          <button class="btn" type="submit" style="margin-left:8px">Add to cart</button>
        </form>
      </div>
    </div>
  </div>
</div>

<script>
  // Modal logic and quick load (using fetch via query param to same file)
  function openQuick(id){
    // fetch quick data via same page (we already can pass quick_view param)
    const url = 'index.php?action=quick_view&id=' + encodeURIComponent(id);
    fetch(url).then(r => r.text()).then(html => {
      // parse returned HTML fragment to find product by id (we used PHP variable $quick when quick_view)
      // Instead of parsing, we request product data via a simple JSON endpoint emulated below.
      fetch('index.php?action=quick_json&id=' + encodeURIComponent(id))
        .then(r => r.json())
        .then(data => {
          document.getElementById('qTitle').innerText = data.title;
          document.getElementById('qCategory').innerText = data.category + ' • ' + data.type;
          document.getElementById('qImage').src = data.image;
          document.getElementById('qPrice').innerText = '$' + parseFloat(data.price).toFixed(2);
          document.getElementById('qInventory').innerText = data.inventory + ' left';
          document.getElementById('qDescription').innerHTML = data.description_html;
          document.getElementById('qProductId').value = data.id;
          document.getElementById('quickModal').style.display = 'flex';
        })
        .catch(()=>{ alert('Failed to load product'); });
    });
  }
  function closeQuick(ev){
    if (ev) ev.stopPropagation();
    document.getElementById('quickModal').style.display = 'none';
  }
  // close modal on escape
  document.addEventListener('keydown', function(e){ if (e.key === 'Escape') closeQuick(); });
</script>

<?php
// Quick JSON endpoint (returns product JSON for modal)
if ($action === 'quick_json' && isset($_GET['id'])) {
    $pid = intval($_GET['id']);
    $stmt = $pdo->prepare("SELECT p.*, u.name AS seller_name FROM products p LEFT JOIN users u ON p.seller_id = u.id WHERE p.id = ?");
    $stmt->execute([$pid]);
    $p = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($p) {
        $out = [
            'id' => (int)$p['id'],
            'title' => $p['title'],
            'description' => $p['description'],
            'description_html' => nl2br(h($p['description'])),
            'price' => (float)$p['price'],
            'inventory' => (int)$p['inventory'],
            'category' => $p['category'],
            'type' => $p['type'],
            'image' => $p['image'] ?: placeholder_img($p['title']),
            'seller_name' => $p['seller_name'],
        ];
        header('Content-Type: application/json');
        echo json_encode($out);
        exit;
    } else {
        header('HTTP/1.1 404 Not Found');
        echo json_encode(['error'=>'Not found']);
        exit;
    }
}
?>

</body>
</html>

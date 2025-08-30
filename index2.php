<?php
// Elegant PHP To-Do App — single-file, classic + efficient
// Storage: SQLite (default). For MySQL/RDS, set env vars DB_DSN, DB_USER, DB_PASS.
// Example MySQL DSN: mysql:host=YOURHOST;dbname=YOURDB;charset=utf8mb4

declare(strict_types=1);
session_start();

// --- CSRF token ---
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$CSRF = $_SESSION['csrf'];

function require_csrf(): void {
    if (!isset($_POST['csrf']) || !hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'])) {
        http_response_code(400);
        exit('Bad request: invalid CSRF token.');
    }
}
function h(string $v): string { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }

// --- Database (SQLite by default; auto-creates DB + table) ---
function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;

    $dsn  = getenv('DB_DSN');
    $user = getenv('DB_USER') ?: '';
    $pass = getenv('DB_PASS') ?: '';

    if (!$dsn) {
        $path = __DIR__ . DIRECTORY_SEPARATOR . 'todo.sqlite';
        $dsn  = 'sqlite:' . $path;
    }

    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    // Initialize schema (idempotent)
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS tasks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT NOT NULL,
            notes TEXT,
            priority INTEGER NOT NULL DEFAULT 0, -- 0=normal, 1=high, -1=low
            due_date TEXT,                       -- ISO date (YYYY-MM-DD)
            completed INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )'
    );

    return $pdo;
}

function redirect(array $params = []): void {
    $base = strtok($_SERVER['REQUEST_URI'] ?? 'index.php', '?') ?: 'index.php';
    $qs   = array_merge($_GET, $params);
    header('Location: ' . $base . ($qs ? ('?' . http_build_query($qs)) : ''));
    exit;
}

// --- Actions ---
$action = $_POST['action'] ?? null;
try {
    if ($action) {
        require_csrf();
        $pdo = db();
        switch ($action) {
            case 'add':
                $title    = trim((string)($_POST['title'] ?? ''));
                $notes    = trim((string)($_POST['notes'] ?? ''));
                $priority = (int)($_POST['priority'] ?? 0);
                $due      = trim((string)($_POST['due_date'] ?? ''));
                if ($title === '') throw new RuntimeException('Title is required.');
                $stmt = $pdo->prepare('INSERT INTO tasks (title, notes, priority, due_date) VALUES (?, ?, ?, ?)');
                $stmt->execute([$title, $notes ?: null, $priority, $due ?: null]);
                redirect(['flash' => 'Task added.']);
                break;

            case 'toggle':
                $id = (int)($_POST['id'] ?? 0);
                $pdo->prepare('UPDATE tasks SET completed = 1 - completed WHERE id = ?')->execute([$id]);
                redirect();
                break;

            case 'edit':
                $id       = (int)($_POST['id'] ?? 0);
                $title    = trim((string)($_POST['title'] ?? ''));
                $notes    = trim((string)($_POST['notes'] ?? ''));
                $priority = (int)($_POST['priority'] ?? 0);
                $due      = trim((string)($_POST['due_date'] ?? ''));
                if ($title === '') throw new RuntimeException('Title is required.');
                $stmt = $pdo->prepare('UPDATE tasks SET title = ?, notes = ?, priority = ?, due_date = ? WHERE id = ?');
                $stmt->execute([$title, $notes ?: null, $priority, $due ?: null, $id]);
                redirect(['flash' => 'Task updated.']);
                break;

            case 'delete':
                $id = (int)($_POST['id'] ?? 0);
                $pdo->prepare('DELETE FROM tasks WHERE id = ?')->execute([$id]);
                redirect(['flash' => 'Task removed.']);
                break;

            case 'clear_completed':
                $pdo->exec('DELETE FROM tasks WHERE completed = 1');
                redirect(['flash' => 'Completed tasks cleared.']);
                break;
        }
    }
} catch (Throwable $e) {
    $err = $e->getMessage();
}

// --- Read / filters ---
$tmpFilter = $_GET['filter'] ?? 'all';
$filter = in_array($tmpFilter, ['all','active','completed'], true) ? $tmpFilter : 'all';
$tmpSort = $_GET['sort'] ?? 'due';
$sort   = in_array($tmpSort, ['due','priority','created'], true) ? $tmpSort : 'due';
$q      = trim((string)($_GET['q'] ?? ''));

$where  = [];
$params = [];
if ($filter === 'active')   { $where[] = 'completed = 0'; }
if ($filter === 'completed'){ $where[] = 'completed = 1'; }
if ($q !== '')              { $where[] = 'title LIKE :q'; $params[':q'] = "%$q%"; }

$order  = match ($sort) {
    'priority' => 'completed ASC, priority DESC, (due_date IS NULL) ASC, due_date ASC, created_at DESC',
    'created'  => 'completed ASC, created_at DESC',
    default    => 'completed ASC, (due_date IS NULL) ASC, due_date ASC, priority DESC, created_at DESC',
};

$sql = 'SELECT * FROM tasks' . ($where ? (' WHERE ' . implode(' AND ', $where)) : '') . ' ORDER BY ' . $order;
$tasks = (function() use ($sql, $params) {
    $st = db()->prepare($sql); $st->execute($params); return $st->fetchAll();
})();

// Stats
$allCount   = (int)db()->query('SELECT COUNT(*) FROM tasks')->fetchColumn();
$doneCount  = (int)db()->query('SELECT COUNT(*) FROM tasks WHERE completed = 1')->fetchColumn();
$activeCount= $allCount - $doneCount;

$flash = isset($_GET['flash']) ? (string)$_GET['flash'] : null;
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>To-Do • Classic PHP</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    body { font-family: Inter, system-ui, -apple-system, Segoe UI, Roboto, Helvetica, Arial, sans-serif; background:#f8f9fb; }
    .app-card { border-radius: 1rem; box-shadow: 0 10px 30px rgba(0,0,0,.06); }
    .todo-title.completed { text-decoration: line-through; opacity:.6; }
    .badge-date { background:#eef3ff; color:#3356d6; }
    .badge-prio-high { background:#ffe9ea; color:#a52834; }
    .badge-prio-low { background:#ecf7f1; color:#0f5132; }
    .btn-icon { padding:.35rem .5rem; }
    details > summary { list-style:none; cursor:pointer; }
    details > summary::-webkit-details-marker { display:none; }
  </style>
</head>
<body>
<div class="container py-5">
  <div class="mx-auto app-card bg-white p-4 p-md-5" style="max-width: 980px;">
    <div class="d-flex align-items-center justify-content-between mb-3">
      <div>
        <h1 class="h3 mb-0">To-Do</h1>
        <small class="text-secondary">Elegant • Efficient • Classic</small>
      </div>
      <form class="d-flex gap-2" method="get">
        <input type="search" name="q" class="form-control" placeholder="Search tasks…" value="<?=h($q)?>">
        <select name="sort" class="form-select">
          <option value="due" <?= $sort==='due'?'selected':'' ?>>Sort: Due first</option>
          <option value="priority" <?= $sort==='priority'?'selected':'' ?>>Sort: Priority</option>
          <option value="created" <?= $sort==='created'?'selected':'' ?>>Sort: Newest</option>
        </select>
        <button class="btn btn-primary" type="submit">Apply</button>
      </form>
    </div>

    <?php if (!empty($err)): ?>
      <div class="alert alert-danger py-2"><?=h($err)?></div>
    <?php elseif ($flash): ?>
      <div class="alert alert-success py-2"><?=h($flash)?></div>
    <?php endif; ?>

    <!-- Add Task Form -->
    <form method="post" class="row g-3 mb-4">
      <input type="hidden" name="csrf" value="<?=h($CSRF)?>">
      <input type="hidden" name="action" value="add">

      <div class="col-12 col-md-6">
        <div class="form-floating">
          <input type="text" class="form-control" id="title" name="title" placeholder="Task title" required>
          <label for="title">Task title</label>
        </div>
      </div>

      <div class="col-6 col-md-3">
        <div class="form-floating">
          <input type="date" class="form-control" id="due" name="due_date" placeholder="Due date">
          <label for="due">Due date</label>
        </div>
      </div>

      <div class="col-6 col-md-3">
        <div class="form-floating">
          <select class="form-select" id="priority" name="priority">
            <option value="1">High</option>
            <option value="0" selected>Normal</option>
            <option value="-1">Low</option>
          </select>
          <label for="priority">Priority</label>
        </div>
      </div>

      <div class="col-12">
        <div class="form-floating">
          <textarea class="form-control" id="notes" name="notes" placeholder="Notes" style="height: 80px"></textarea>
          <label for="notes">Notes (optional)</label>
        </div>
      </div>

      <div class="col-12">
        <button class="btn btn-primary" type="submit">Add Task</button>
      </div>
    </form>

    <!-- Toolbar: filters + clear completed (separate form, not nested) -->
    <div class="d-flex align-items-center gap-2 mb-3">
      <div class="btn-group">
        <a class="btn btn-outline-secondary <?= $filter==='all'?'active':'' ?>" href="?<?=http_build_query(['filter'=>'all','q'=>$q,'sort'=>$sort])?>">All (<?= $allCount ?>)</a>
        <a class="btn btn-outline-secondary <?= $filter==='active'?'active':'' ?>" href="?<?=http_build_query(['filter'=>'active','q'=>$q,'sort'=>$sort])?>">Active (<?= $activeCount ?>)</a>
        <a class="btn btn-outline-secondary <?= $filter==='completed'?'active':'' ?>" href="?<?=http_build_query(['filter'=>'completed','q'=>$q,'sort'=>$sort])?>">Done (<?= $doneCount ?>)</a>
      </div>
      <?php if ($doneCount > 0): ?>
        <form method="post" class="ms-auto" onsubmit="return confirm('Clear all completed tasks?');">
          <input type="hidden" name="csrf" value="<?=h($CSRF)?>">
          <input type="hidden" name="action" value="clear_completed">
          <button class="btn btn-outline-danger">Clear Completed</button>
        </form>
      <?php endif; ?>
    </div>

    <!-- Task list -->
    <?php if (!$tasks): ?>
      <div class="text-center text-secondary py-5">No tasks match your view.</div>
    <?php else: ?>
      <ul class="list-group list-group-flush">
        <?php foreach ($tasks as $t): ?>
          <li class="list-group-item px-0 py-3">
            <div class="d-flex align-items-start gap-3">
              <!-- Toggle (own form) -->
              <form method="post" class="me-1">
                <input type="hidden" name="csrf" value="<?=h($CSRF)?>">
                <input type="hidden" name="action" value="toggle">
                <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                <button class="btn btn-outline-secondary btn-icon" title="Toggle done" aria-label="Toggle">
                  <?= $t['completed'] ? '✔' : '○' ?>
                </button>
              </form>

              <div class="flex-grow-1">
                <div class="d-flex flex-wrap align-items-center gap-2">
                  <span class="fw-semibold todo-title <?= $t['completed'] ? 'completed' : '' ?>"><?= h($t['title']) ?></span>
                  <?php if (!empty($t['due_date'])): ?>
                    <span class="badge badge-date rounded-pill">Due <?= h($t['due_date']) ?></span>
                  <?php endif; ?>
                  <?php if ((int)$t['priority'] === 1): ?>
                    <span class="badge badge-prio-high rounded-pill">High</span>
                  <?php elseif ((int)$t['priority'] === -1): ?>
                    <span class="badge badge-prio-low rounded-pill">Low</span>
                  <?php endif; ?>
                </div>

                <?php if (!empty($t['notes'])): ?>
                  <div class="text-secondary small mt-1" style="white-space: pre-wrap;"><?= h($t['notes']) ?></div>
                <?php endif; ?>
                <div class="text-secondary small mt-1">Added <?= h($t['created_at']) ?></div>

                <details class="mt-2">
                  <summary class="text-decoration-underline small">Quick edit</summary>

                  <!-- Edit (own form) -->
                  <form method="post" class="mt-2">
                    <input type="hidden" name="csrf" value="<?=h($CSRF)?>">
                    <input type="hidden" name="action" value="edit">
                    <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                    <div class="row g-2">
                      <div class="col-12 col-md-5">
                        <input type="text" class="form-control" name="title" value="<?= h($t['title']) ?>" required>
                      </div>
                      <div class="col-6 col-md-3">
                        <input type="date" class="form-control" name="due_date" value="<?= h((string)$t['due_date']) ?>">
                      </div>
                      <div class="col-6 col-md-2">
                        <select class="form-select" name="priority">
                          <option value="1"  <?= (int)$t['priority']===1?'selected':'' ?>>High</option>
                          <option value="0"  <?= (int)$t['priority']===0?'selected':'' ?>>Normal</option>
                          <option value="-1" <?= (int)$t['priority']===-1?'selected':'' ?>>Low</option>
                        </select>
                      </div>
                      <div class="col-12">
                        <textarea class="form-control" name="notes" rows="2"><?= h((string)$t['notes']) ?></textarea>
                      </div>
                      <div class="col-12">
                        <button class="btn btn-primary btn-sm" type="submit">Save</button>
                      </div>
                    </div>
                  </form>

                  <!-- Delete (own form; not nested inside Edit) -->
                  <form method="post" class="mt-2" onsubmit="return confirm('Delete this task?');">
                    <input type="hidden" name="csrf" value="<?=h($CSRF)?>">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                    <button class="btn btn-outline-danger btn-sm" type="submit">Delete</button>
                  </form>
                </details>
              </div>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>

    <hr class="my-4">
    <div class="text-secondary small">
      <strong>Storage:</strong> SQLite file (<code>todo.sqlite</code>) in this folder by default. To use MySQL/RDS, set
      <code>DB_DSN</code>, <code>DB_USER</code>, <code>DB_PASS</code> in the web server env.
    </div>
  </div>
</div>
</body>
</html>

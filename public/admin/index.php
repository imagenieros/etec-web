<?php
/* =========================================================
   CREDENCIALES DEL PANEL
   No viven en el repo (es público). Se leen de un archivo FUERA del
   webroot: en el server, ~/etec-admin-config.php (al lado de public_html).
   Formato:
     <?php return ['user' => 'admin', 'pass_hash' => '<password_hash(...)>'];
   Generar el hash con:
     php -r 'echo password_hash("LA_CLAVE", PASSWORD_DEFAULT), "\n";'
   Para probar local: crear etec-admin-config.php en la raiz del repo (esta en .gitignore).
   ========================================================= */
$CONFIG_FILE = dirname(__DIR__, 2) . '/etec-admin-config.php';
$config = is_file($CONFIG_FILE) ? require $CONFIG_FILE : null;

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

if (!is_array($config) || empty($config['user']) || empty($config['pass_hash'])) {
    http_response_code(503);
    exit('Panel deshabilitado: falta la configuración de credenciales en el server.');
}

session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/admin/',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_name('etec_admin');
session_start();

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$csrf_ok = hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''));

/* Limite de intentos de login por IP (5 fallidos -> 15 minutos bloqueado). */
const MAX_INTENTOS = 5;
const BLOQUEO_SEG  = 900;
$THROTTLE_FILE = sys_get_temp_dir() . '/etec_admin_' . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '') . '.json';
function throttle_read($f) {
    $t = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    if (!is_array($t) || time() - ($t['desde'] ?? 0) > BLOQUEO_SEG) $t = ['n' => 0, 'desde' => time()];
    return $t;
}

/* Archivo de datos: vive en public_html/data/ (fuera del build,
   para que los deploys no lo sobreescriban). */
$DATA_DIR  = __DIR__ . '/../data';
$DATA_FILE = $DATA_DIR . '/horario.json';

$defaults = [
    'dias'  => 'Sábados y Domingos',
    'desde' => '16:00',
    'hasta' => '19:00',
];

function load_horario($file, $defaults) {
    if (is_file($file)) {
        $j = json_decode(file_get_contents($file), true);
        if (is_array($j)) return array_merge($defaults, $j);
    }
    return $defaults;
}

$msg = '';
$error = '';

/* ==== LOGOUT (por POST con CSRF, para que un link ajeno no lo dispare) ==== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'logout' && $csrf_ok) {
    $_SESSION = [];
    session_destroy();
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}

/* ==== LOGIN ==== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'login') {
    $t = throttle_read($THROTTLE_FILE);
    if ($t['n'] >= MAX_INTENTOS) {
        $error = 'Demasiados intentos. Probá de nuevo en 15 minutos.';
    } elseif ($csrf_ok
        && hash_equals((string)$config['user'], (string)($_POST['user'] ?? ''))
        && password_verify((string)($_POST['pass'] ?? ''), $config['pass_hash'])) {
        @unlink($THROTTLE_FILE);
        session_regenerate_id(true);
        $_SESSION['auth'] = true;
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    } else {
        $t['n']++;
        @file_put_contents($THROTTLE_FILE, json_encode($t), LOCK_EX);
        $error = 'Usuario o contraseña incorrectos.';
    }
}

$auth = !empty($_SESSION['auth']);

/* ==== GUARDAR HORARIO ==== */
if ($auth && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save') {
    $dias  = trim($_POST['dias'] ?? '');
    $desde = trim($_POST['desde'] ?? '');
    $hasta = trim($_POST['hasta'] ?? '');
    $hora  = '/^([01]\d|2[0-3]):[0-5]\d$/';

    if (!$csrf_ok) {
        $error = 'La sesión expiró. Recargá la página e intentá de nuevo.';
    } elseif ($dias === '' || $desde === '' || $hasta === '') {
        $error = 'Completá todos los campos.';
    } elseif (mb_strlen($dias) > 80 || !preg_match($hora, $desde) || !preg_match($hora, $hasta)) {
        $error = 'Datos inválidos: los días hasta 80 caracteres y las horas en formato HH:MM.';
    } else {
        if (!is_dir($DATA_DIR)) @mkdir($DATA_DIR, 0755, true);
        $data = ['dias' => $dias, 'desde' => $desde, 'hasta' => $hasta];
        $ok = @file_put_contents(
            $DATA_FILE,
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        );
        if ($ok !== false) {
            $msg = 'Horario actualizado. Ya se ve en la web.';
        } else {
            $error = 'No se pudo guardar. Revisá permisos de escritura en /data.';
        }
    }
}

$h = load_horario($DATA_FILE, $defaults);
function e($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Panel · Espacio TEC</title>
    <style>
        :root {
            --bg: #f3f4f6;
            --card: #ffffff;
            --ink: #111827;
            --muted: #6b7280;
            --line: #e5e7eb;
            --accent: #db2777;
            --accent-ink: #ffffff;
            --ok-bg: #ecfdf5; --ok-ink: #065f46;
            --err-bg: #fef2f2; --err-ink: #991b1b;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            background: var(--bg);
            color: var(--ink);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .card {
            background: var(--card);
            width: 100%;
            max-width: 460px;
            border-radius: 18px;
            box-shadow: 0 10px 40px rgba(17,24,39,0.10);
            padding: 32px;
        }
        .brand {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 24px;
        }
        .brand .logo {
            width: 40px; height: 40px;
            border-radius: 10px;
            background: var(--ink);
            color: #fff;
            display: flex; align-items: center; justify-content: center;
            font-weight: 800; font-size: 18px;
        }
        .brand h1 { font-size: 18px; margin: 0; }
        .brand p { margin: 0; font-size: 13px; color: var(--muted); }
        label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            margin: 16px 0 6px;
        }
        input[type=text], input[type=password], input[type=time] {
            width: 100%;
            padding: 12px 14px;
            font-size: 16px;
            border: 1px solid var(--line);
            border-radius: 10px;
            background: #fff;
            color: var(--ink);
        }
        input:focus { outline: none; border-color: var(--accent); box-shadow: 0 0 0 3px rgba(219,39,119,0.15); }
        .row { display: flex; gap: 12px; }
        .row > div { flex: 1; }
        button {
            width: 100%;
            margin-top: 22px;
            padding: 13px;
            font-size: 15px;
            font-weight: 700;
            color: var(--accent-ink);
            background: var(--accent);
            border: none;
            border-radius: 10px;
            cursor: pointer;
            transition: filter .15s;
        }
        button:hover { filter: brightness(1.08); }
        .alert { padding: 12px 14px; border-radius: 10px; font-size: 14px; margin-bottom: 8px; }
        .alert.ok  { background: var(--ok-bg);  color: var(--ok-ink); }
        .alert.err { background: var(--err-bg); color: var(--err-ink); }
        .preview {
            margin-top: 22px;
            padding: 14px 16px;
            background: var(--bg);
            border-radius: 10px;
            font-size: 14px;
            color: var(--muted);
        }
        .preview strong { color: var(--ink); }
        .topbar {
            display: flex; justify-content: space-between; align-items: center;
            margin-bottom: 20px;
        }
        .logout { width: auto; margin: 0; padding: 0; background: none; font-size: 13px; font-weight: 400; color: var(--muted); }
        .logout:hover { color: var(--accent); }
        @media (max-width: 420px) {
            .card { padding: 24px; }
            .row { flex-direction: column; gap: 0; }
        }
    </style>
</head>
<body>
    <div class="card">
        <div class="brand">
            <div class="logo">ET</div>
            <div>
                <h1>Espacio TEC</h1>
                <p>Panel de configuración</p>
            </div>
        </div>

        <?php if ($msg): ?><div class="alert ok"><?= e($msg) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert err"><?= e($error) ?></div><?php endif; ?>

        <?php if (!$auth): ?>
            <form method="post" autocomplete="off">
                <input type="hidden" name="action" value="login">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                <label for="user">Usuario</label>
                <input type="text" id="user" name="user" required autofocus>
                <label for="pass">Contraseña</label>
                <input type="password" id="pass" name="pass" required>
                <button type="submit">Ingresar</button>
            </form>
        <?php else: ?>
            <div class="topbar">
                <strong>Horario del museo</strong>
                <form method="post" style="margin:0">
                    <input type="hidden" name="action" value="logout">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                    <button type="submit" class="logout">Salir</button>
                </form>
            </div>
            <form method="post">
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                <label for="dias">Días de apertura</label>
                <input type="text" id="dias" name="dias" value="<?= e($h['dias']) ?>" required>
                <div class="row">
                    <div>
                        <label for="desde">Desde</label>
                        <input type="time" id="desde" name="desde" value="<?= e($h['desde']) ?>" required>
                    </div>
                    <div>
                        <label for="hasta">Hasta</label>
                        <input type="time" id="hasta" name="hasta" value="<?= e($h['hasta']) ?>" required>
                    </div>
                </div>
                <button type="submit">Guardar horario</button>
            </form>
            <div class="preview">
                Se mostrará en la web como:<br>
                <strong><?= e($h['dias']) ?> de <?= e($h['desde']) ?> a <?= e($h['hasta']) ?>. Thompson 665, Bahía Blanca.</strong>
            </div>
        <?php endif; ?>
    </div>
</body>
</html>

<?php
declare(strict_types=1);

const ADMIN_TYPES = [
    'oral_comprimido' => ['Oral (comprimido)', 'bi-capsule'],
    'oral_liquido'    => ['Oral (líquido)', 'bi-cup-straw'],
    'gotas'           => ['Gotas', 'bi-droplet'],
    'topica'          => ['Aplicação tópica', 'bi-hand-index'],
    'pomada'          => ['Pomada', 'bi-bandaid'],
    'colirio'         => ['Colírio', 'bi-eye'],
    'injecao'         => ['Injeção', 'bi-prescription2'],
    'outros'          => ['Outros', 'bi-three-dots'],
];

const FREQUENCIES = [
    '1x'       => 'Uma vez ao dia',
    '2x'       => 'Duas vezes ao dia',
    '3x'       => 'Três vezes ao dia',
    'interval' => 'A cada X horas',
    'custom'   => 'Horários personalizados',
];

const WEEKDAYS_SHORT = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
const MONTHS = ['', 'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];

const SETTINGS_DEFAULTS = [
    'notifications_enabled' => '1',
    'notify_exact'          => '1',
    'remind_5'              => '1',
    'remind_15'             => '1',
    'late_alert'            => '1',
    'late_minutes'          => '60',
    'advance_minutes'       => '0',
    'postpone_minutes'      => '15',
    'overdue_minutes'       => '30',
    'ha_enabled'            => '0',
    'ha_url'                => '',
    'ha_token_enc'          => '',
    'ha_mode'               => 'alexa_media',
    'ha_notify_service'     => 'alexa_media',
    'ha_devices'            => '[]',
    'ha_volume'             => '',
    'ha_stages'             => '["due","r15","late","snooze"]',
];

function e(mixed $s): string
{
    return htmlspecialchars((string) ($s ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? '') == '443');
}

/** URL absoluta (usada nas notificações, que precisam de links completos). */
function app_url(string $path = ''): string
{
    $base = rtrim((string) env('APP_URL', ''), '/');
    if ($base === '' && PHP_SAPI !== 'cli') {
        $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
        $dir = preg_replace('#/api$#', '', $dir);
        $base = (is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir;
    }
    return $base . '/' . ltrim($path, '/');
}

function now(): DateTimeImmutable
{
    return new DateTimeImmutable('now');
}

// ---------------------------------------------------------------- settings

function settings_all(bool $reload = false): array
{
    static $cache = null;
    if ($cache === null || $reload) {
        $cache = SETTINGS_DEFAULTS;
        foreach (q('SELECT `key`, `value` FROM settings')->fetchAll() as $r) {
            $cache[$r['key']] = $r['value'];
        }
    }
    return $cache;
}

function setting(string $key, ?string $default = null): ?string
{
    return settings_all()[$key] ?? $default;
}

function setting_bool(string $key): bool
{
    return setting($key) === '1';
}

function set_setting(string $key, ?string $value): void
{
    q('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)', [$key, $value]);
    settings_all(true);
}

// ---------------------------------------------------------------- respostas

function redirect(string $to): never
{
    header('Location: ' . $to);
    exit;
}

function json_out(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function is_api(): bool
{
    return str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/');
}

function flash(string $msg, string $type = 'success'): void
{
    $_SESSION['flash'][] = [$type, $msg];
}

function take_flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function post(string $key, mixed $default = ''): mixed
{
    $v = $_POST[$key] ?? $default;
    return is_string($v) ? trim($v) : $v;
}

/** Corpo JSON das chamadas fetch(). */
function json_body(): array
{
    $raw = file_get_contents('php://input') ?: '';
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

// ---------------------------------------------------------------- CSRF

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_valid(): bool
{
    $sent = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return is_string($sent) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $sent);
}

function csrf_check(): void
{
    if (!csrf_valid()) {
        if (is_api()) {
            json_out(['ok' => false, 'error' => 'Sessão expirada. Recarregue a página.'], 419);
        }
        http_response_code(419);
        exit('Sessão expirada. Volte e recarregue a página.');
    }
}

// ---------------------------------------------------------------- segurança

function app_key(): string
{
    $k = (string) env('APP_KEY', '');
    if (strlen($k) < 16) {
        throw new RuntimeException('APP_KEY ausente ou curta no .env');
    }
    return $k;
}

/** Token assinado que autoriza ações rápidas na própria notificação (sem precisar de sessão). */
function dose_token(int $doseId): string
{
    return substr(hash_hmac('sha256', 'dose:' . $doseId, app_key()), 0, 32);
}

function dose_token_valid(int $doseId, string $token): bool
{
    return $token !== '' && hash_equals(dose_token($doseId), $token);
}

function secret_encrypt(string $plain): string
{
    $key = hash('sha256', app_key(), true);
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $ct);
}

function secret_decrypt(string $enc): string
{
    $raw = base64_decode($enc, true);
    if ($raw === false || strlen($raw) < 29) {
        return '';
    }
    $key = hash('sha256', app_key(), true);
    $out = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $out === false ? '' : $out;
}

// ---------------------------------------------------------------- upload de imagens

/**
 * Valida e salva uma imagem enviada. Retorna o caminho relativo a public/ (ex.: uploads/meds/ab12.jpg)
 * ou null se nenhum arquivo foi enviado. Lança RuntimeException se o arquivo for inválido.
 */
function upload_image(string $field, string $subdir): ?string
{
    $f = $_FILES[$field] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($f['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Falha no envio da imagem (código ' . $f['error'] . ').');
    }
    if ($f['size'] > 10 * 1024 * 1024) {
        throw new RuntimeException('A imagem deve ter no máximo 10 MB.');
    }
    if (!is_uploaded_file($f['tmp_name'])) {
        throw new RuntimeException('Envio inválido.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    if (!isset($allowed[$mime]) || @getimagesize($f['tmp_name']) === false) {
        throw new RuntimeException('Formato não aceito. Envie JPG, PNG, WEBP ou GIF.');
    }

    $name = bin2hex(random_bytes(16));
    $destDir = ROOT . '/public/uploads/' . $subdir;
    if (!is_dir($destDir)) {
        mkdir($destDir, 0775, true);
    }

    // Com GD: redimensiona, corrige rotação e regrava como JPEG (remove metadados e qualquer conteúdo embutido)
    if (function_exists('imagecreatefromstring')) {
        $img = @imagecreatefromstring((string) file_get_contents($f['tmp_name']));
        if ($img !== false) {
            if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
                $exif = @exif_read_data($f['tmp_name']);
                $rot = [3 => 180, 6 => -90, 8 => 90][$exif['Orientation'] ?? 0] ?? 0;
                if ($rot) {
                    $img = imagerotate($img, $rot, 0);
                }
            }
            $w = imagesx($img);
            $h = imagesy($img);
            $max = 1024;
            $scale = min(1, $max / max($w, $h));
            $nw = max(1, (int) round($w * $scale));
            $nh = max(1, (int) round($h * $scale));
            $out = imagecreatetruecolor($nw, $nh);
            imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
            imagecopyresampled($out, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
            $rel = "uploads/$subdir/$name.jpg";
            imagejpeg($out, ROOT . '/public/' . $rel, 84);
            imagedestroy($img);
            imagedestroy($out);
            return $rel;
        }
    }

    $rel = "uploads/$subdir/$name." . $allowed[$mime];
    if (!move_uploaded_file($f['tmp_name'], ROOT . '/public/' . $rel)) {
        throw new RuntimeException('Não foi possível salvar a imagem.');
    }
    return $rel;
}

function delete_upload(?string $rel): void
{
    if ($rel && str_starts_with($rel, 'uploads/') && !str_contains($rel, '..')) {
        @unlink(ROOT . '/public/' . $rel);
    }
}

// ---------------------------------------------------------------- formatação

function fmt_time(string $dt): string
{
    return date('H:i', strtotime($dt));
}

function fmt_date(string $dt): string
{
    return date('d/m/Y', strtotime($dt));
}

function fmt_datetime(?string $dt): string
{
    return $dt ? date('d/m/Y H:i', strtotime($dt)) : '—';
}

/** "hoje", "amanhã", "ontem" ou dd/mm. */
function fmt_day(string $dt): string
{
    $d = date('Y-m-d', strtotime($dt));
    return match ($d) {
        date('Y-m-d') => 'hoje',
        date('Y-m-d', strtotime('+1 day')) => 'amanhã',
        date('Y-m-d', strtotime('-1 day')) => 'ontem',
        default => date('d/m', strtotime($dt)),
    };
}

function fmt_relative(string $dt): string
{
    $diff = strtotime($dt) - time();
    $abs = abs($diff);
    if ($abs < 60) {
        return 'agora';
    }
    $m = (int) round($abs / 60);
    $txt = $m < 60 ? "$m min" : (intdiv($m, 60) . 'h' . ($m % 60 ? sprintf('%02d', $m % 60) : ''));
    return $diff > 0 ? "em $txt" : "há $txt";
}

function dosage_text(array $m): string
{
    return trim(str_replace('.', ',', (string) $m['dosage']) . ' ' . $m['unit']);
}

function photo_url(?string $rel, string $fallback = 'assets/img/med-placeholder.svg'): string
{
    return $rel ? $rel : $fallback;
}

function weekdays_text(int $mask): string
{
    if (($mask & 127) === 127) {
        return 'todos os dias';
    }
    $d = [];
    for ($i = 0; $i < 7; $i++) {
        if ($mask & (1 << $i)) {
            $d[] = WEEKDAYS_SHORT[$i];
        }
    }
    return implode(', ', $d);
}

// ---------------------------------------------------------------- pets (vários cachorros)

/** Todos os pets, indexados pelo id. */
function pets_all(bool $reload = false): array
{
    static $all = null;
    if ($all === null || $reload) {
        $all = [];
        foreach (q('SELECT * FROM pets ORDER BY id')->fetchAll() as $p) {
            $all[(int) $p['id']] = $p;
        }
    }
    return $all;
}

function pet_by_id(int $id): ?array
{
    return pets_all()[$id] ?? null;
}

function multi_pets(): bool
{
    return count(pets_all()) > 1;
}

/**
 * Pet em destaque: o filtrado no momento ou, sem filtro, o primeiro cadastrado.
 * Usado no cabeçalho e como padrão em formulários.
 */
function pet(): ?array
{
    $f = PHP_SAPI === 'cli' ? 0 : pet_filter();
    return $f ? pet_by_id($f) : (array_values(pets_all())[0] ?? null);
}

/**
 * Filtro de pet escolhido nas telas (0 = todos). Fica salvo na sessão.
 * Use ?pet=ID para trocar e ?pet=0 para ver todos.
 */
function pet_filter(): int
{
    if (isset($_GET['pet']) && ctype_digit((string) $_GET['pet'])) {
        $_SESSION['pet_filter'] = (int) $_GET['pet'];
    }
    $f = (int) ($_SESSION['pet_filter'] ?? 0);
    if ($f && !pet_by_id($f)) {
        $f = $_SESSION['pet_filter'] = 0;
    }
    return multi_pets() ? $f : 0;
}

/** Trecho SQL para filtrar pelo pet escolhido (coluna m.pet_id). */
function pet_where(array &$params, string $col = 'm.pet_id'): string
{
    $f = pet_filter();
    if (!$f) {
        return '';
    }
    $params[] = $f;
    return " AND $col = ?";
}

function pet_photo(?array $p): string
{
    return $p && $p['photo'] ? $p['photo'] : 'assets/img/pet-placeholder.svg';
}

/** Barra de "chips" para escolher o pet (só aparece com 2+ pets). */
function pet_filter_bar(array $keep = []): string
{
    if (!multi_pets()) {
        return '';
    }
    $cur = pet_filter();
    $link = fn(int $id) => '?' . http_build_query(array_merge($keep, ['pet' => $id]));
    $html = '<div class="pet-chips mb-3" role="tablist" aria-label="Escolher pet">'
        . '<a href="' . e($link(0)) . '" class="pet-chip ' . ($cur === 0 ? 'active' : '') . '"><i class="bi bi-grid-3x3-gap-fill"></i> Todos</a>';
    foreach (pets_all() as $id => $p) {
        $html .= '<a href="' . e($link($id)) . '" class="pet-chip ' . ($cur === $id ? 'active' : '') . '">'
            . '<img src="' . e(pet_photo($p)) . '" alt=""> ' . e($p['name']) . '</a>';
    }
    return $html . '</div>';
}

/** Selo pequeno com o nome do pet (para listas quando há vários). */
function pet_tag(array $row): string
{
    if (!multi_pets() || empty($row['pet_name'])) {
        return '';
    }
    return '<span class="pet-tag"><img src="' . e(pet_photo(['photo' => $row['pet_photo'] ?? null])) . '" alt="">' . e($row['pet_name']) . '</span>';
}

function pet_age(?string $birth): string
{
    if (!$birth) {
        return '';
    }
    $diff = (new DateTime($birth))->diff(new DateTime());
    if ($diff->y > 0) {
        return $diff->y . ($diff->y === 1 ? ' ano' : ' anos');
    }
    return $diff->m . ($diff->m === 1 ? ' mês' : ' meses');
}

function app_log(string $file, string $msg): void
{
    @file_put_contents(ROOT . "/storage/logs/$file.log", '[' . date('Y-m-d H:i:s') . "] $msg\n", FILE_APPEND);
}

<?php
session_set_cookie_params(array(
    'lifetime' => 0,
    'path' => '/',
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
));
session_start();

header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

const DATA_DIR = __DIR__ . '/data';
const PUBLIC_FILE = DATA_DIR . '/posts.json';
const LIBRARY_FILE = DATA_DIR . '/library.php';
const CONFIG_FILE = DATA_DIR . '/admin-config.php';
const ATTEMPT_FILE = DATA_DIR . '/login-attempts.json';
const UPLOAD_DIR = __DIR__ . '/images/blog';

if (!is_dir(DATA_DIR)) {
    mkdir(DATA_DIR, 0755, true);
}
if (!is_dir(UPLOAD_DIR)) {
    mkdir(UPLOAD_DIR, 0755, true);
}

function h($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function csrf_token() {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function check_csrf() {
    $sent = isset($_POST['csrf']) ? (string) $_POST['csrf'] : '';
    $known = isset($_SESSION['csrf']) ? (string) $_SESSION['csrf'] : '';
    if ($sent === '' || $known === '' || !hash_equals($known, $sent)) {
        http_response_code(400);
        exit('ページを再読み込みして、もう一度操作してください。');
    }
}

function guarded_php($returnExpression) {
    return "<?php\n"
        . "if (realpath(isset(\$_SERVER['SCRIPT_FILENAME']) ? \$_SERVER['SCRIPT_FILENAME'] : '') === realpath(__FILE__)) {\n"
        . "    http_response_code(404);\n"
        . "    exit;\n"
        . "}\n"
        . 'return ' . $returnExpression . ";\n";
}

function write_file($path, $contents) {
    $tmp = $path . '.tmp';
    if (file_put_contents($tmp, $contents, LOCK_EX) === false) {
        return false;
    }
    if (!rename($tmp, $path)) {
        return false;
    }
    clearstatcache(true, $path);
    if (function_exists('opcache_invalidate')) {
        opcache_invalidate($path, true);
    }
    return true;
}

function password_is_set() {
    return is_file(CONFIG_FILE);
}

function password_hash_value() {
    if (!password_is_set()) {
        return '';
    }
    $hash = include CONFIG_FILE;
    return is_string($hash) ? $hash : '';
}

function load_posts() {
    if (is_file(LIBRARY_FILE)) {
        clearstatcache(true, LIBRARY_FILE);
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate(LIBRARY_FILE, true);
        }
        $source = file_get_contents(LIBRARY_FILE);
        if (is_string($source) && preg_match("/base64_decode\\('([A-Za-z0-9+\\/=]+)'\\)/", $source, $matches)) {
            $json = base64_decode($matches[1], true);
            $posts = $json === false ? null : json_decode($json, true);
            if (is_array($posts)) {
                usort($posts, 'compare_posts');
                return array_values($posts);
            }
        }
        $posts = include LIBRARY_FILE;
        if (!is_array($posts)) {
            return array();
        }
        usort($posts, 'compare_posts');
        return array_values($posts);
    }
    if (!is_file(PUBLIC_FILE)) {
        return array();
    }
    clearstatcache(true, PUBLIC_FILE);
    $posts = json_decode(file_get_contents(PUBLIC_FILE), true);
    if (!is_array($posts)) {
        return array();
    }
    usort($posts, 'compare_posts');
    return array_values($posts);
}

function compare_posts($a, $b) {
    $byDate = strcmp(isset($b['date']) ? $b['date'] : '', isset($a['date']) ? $a['date'] : '');
    if ($byDate !== 0) {
        return $byDate;
    }
    $aCreated = isset($a['created']) ? (int) $a['created'] : 0;
    $bCreated = isset($b['created']) ? (int) $b['created'] : 0;
    if ($aCreated === $bCreated) {
        return 0;
    }
    return ($aCreated < $bCreated) ? 1 : -1;
}

function save_posts($posts) {
    usort($posts, 'compare_posts');
    $posts = array_values($posts);
    $json = json_encode($posts, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json === false) {
        return false;
    }
    $library = guarded_php("json_decode(base64_decode('" . base64_encode($json) . "'), true)");
    $public = array();
    foreach ($posts as $post) {
        if (!empty($post['published'])) {
            $public[] = $post;
        }
    }
    $publicJson = json_encode($public, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($publicJson === false) {
        return false;
    }
    return write_file(LIBRARY_FILE, $library) && write_file(PUBLIC_FILE, $publicJson . "\n");
}

function find_post($posts, $id) {
    foreach ($posts as $index => $post) {
        if (isset($post['id']) && $post['id'] === $id) {
            return $index;
        }
    }
    return -1;
}

function safe_text($value, $max) {
    $value = trim(str_replace("\r\n", "\n", (string) $value));
    if (function_exists('mb_substr')) {
        return mb_substr($value, 0, $max, 'UTF-8');
    }
    return substr($value, 0, $max);
}

function safe_image_path($path) {
    $path = str_replace('\\', '/', (string) $path);
    if (preg_match('#^images/[A-Za-z0-9._/-]+$#', $path) && strpos($path, '..') === false) {
        return $path;
    }
    return '';
}

function client_ip() {
    return isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'unknown';
}

function login_blocked() {
    if (!is_file(ATTEMPT_FILE)) {
        return false;
    }
    $data = json_decode(file_get_contents(ATTEMPT_FILE), true);
    if (!is_array($data) || !isset($data[client_ip()])) {
        return false;
    }
    $entry = $data[client_ip()];
    return !empty($entry['until']) && $entry['until'] > time();
}

function record_login_failure() {
    $data = array();
    if (is_file(ATTEMPT_FILE)) {
        $decoded = json_decode(file_get_contents(ATTEMPT_FILE), true);
        if (is_array($decoded)) {
            $data = $decoded;
        }
    }
    $ip = client_ip();
    $count = isset($data[$ip]['count']) ? (int) $data[$ip]['count'] : 0;
    $count++;
    $data[$ip] = array(
        'count' => $count,
        'until' => $count >= 5 ? time() + 300 : 0,
    );
    if ($count >= 5) {
        $data[$ip]['count'] = 0;
    }
    write_file(ATTEMPT_FILE, json_encode($data));
}

function clear_login_failure() {
    if (!is_file(ATTEMPT_FILE)) {
        return;
    }
    $data = json_decode(file_get_contents(ATTEMPT_FILE), true);
    if (!is_array($data)) {
        return;
    }
    unset($data[client_ip()]);
    write_file(ATTEMPT_FILE, json_encode($data));
}

function logged_in() {
    return !empty($_SESSION['blog_admin']);
}

function flash($message) {
    $_SESSION['flash'] = $message;
}

function take_flash() {
    if (empty($_SESSION['flash'])) {
        return '';
    }
    $message = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $message;
}

function ini_bytes($value) {
    $value = trim((string) $value);
    if ($value === '') {
        return 0;
    }
    $unit = strtolower(substr($value, -1));
    $number = (float) $value;
    if ($unit === 'g') {
        return (int) ($number * 1024 * 1024 * 1024);
    }
    if ($unit === 'm') {
        return (int) ($number * 1024 * 1024);
    }
    if ($unit === 'k') {
        return (int) ($number * 1024);
    }
    return (int) $number;
}

function server_upload_limit() {
    $upload = ini_bytes(ini_get('upload_max_filesize'));
    $post = ini_bytes(ini_get('post_max_size'));
    if ($upload <= 0) {
        return $post;
    }
    if ($post <= 0) {
        return $upload;
    }
    return min($upload, $post);
}

function upload_limit_label() {
    $limit = server_upload_limit();
    if ($limit <= 0) {
        return 'サーバーの上限';
    }
    return format_megabytes($limit);
}

function format_megabytes($bytes) {
    if ($bytes <= 0) {
        return '0MB';
    }
    $mb = $bytes / (1024 * 1024);
    if ($mb >= 10) {
        return (string) (int) round($mb) . 'MB';
    }
    return rtrim(rtrim(number_format($mb, 1, '.', ''), '0'), '.') . 'MB';
}

function store_upload($file) {
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return array('', '');
    }
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
        return array('', '画像が大きすぎます。このサーバーでは ' . upload_limit_label() . ' までです。');
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return array('', '画像をアップロードできませんでした。');
    }
    $limit = server_upload_limit();
    if ($limit > 0 && $file['size'] > $limit) {
        return array('', '画像は ' . format_megabytes($limit) . ' 以下にしてください。');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    $extensions = array(
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    );
    if (!isset($extensions[$mime])) {
        return array('', '使える画像は JPG、PNG、WEBP、GIF です。');
    }
    $name = bin2hex(random_bytes(8)) . '.' . $extensions[$mime];
    $destination = UPLOAD_DIR . '/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        return array('', '画像を保存できませんでした。');
    }
    return array('images/blog/' . $name, '');
}

function store_media($file) {
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return array('', 'ファイルを選んでください。');
    }
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
        return array('', 'ファイルが大きすぎます。このサーバーでは ' . upload_limit_label() . ' までです。');
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return array('', 'ファイルをアップロードできませんでした。');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    $extensions = array(
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'video/quicktime' => 'mov',
    );
    if (!isset($extensions[$mime])) {
        return array('', '使える形式は JPG、PNG、WEBP、GIF、MP4、WEBM、MOV です。');
    }
    $isVideo = strpos($mime, 'video/') === 0;
    $limit = server_upload_limit();
    if ($limit > 0 && $file['size'] > $limit) {
        return array('', ($isVideo ? '動画' : '写真') . 'は ' . format_megabytes($limit) . ' 以下にしてください。');
    }
    $name = bin2hex(random_bytes(8)) . '.' . $extensions[$mime];
    $destination = UPLOAD_DIR . '/' . $name;
    if (!is_uploaded_file($file['tmp_name']) || !move_uploaded_file($file['tmp_name'], $destination)) {
        return array('', 'ファイルを保存できませんでした。');
    }
    return array('images/blog/' . $name, '');
}

function body_media_paths($text) {
    $paths = array();
    if (preg_match_all('#images/blog/[A-Za-z0-9]+\.(?:jpg|jpeg|png|webp|gif|mp4|webm|mov)#i', (string) $text, $matches)) {
        foreach ($matches[0] as $path) {
            $safe = safe_image_path($path);
            if ($safe !== '') {
                $paths[$safe] = true;
            }
        }
    }
    return $paths;
}

function paths_used_by_posts($posts) {
    $used = array();
    foreach ($posts as $post) {
        if (!empty($post['image'])) {
            $safe = safe_image_path($post['image']);
            if ($safe !== '') {
                $used[$safe] = true;
            }
        }
        foreach (body_media_paths(isset($post['body']) ? $post['body'] : '') as $path => $unused) {
            $used[$path] = true;
        }
    }
    return $used;
}

function release_unused_media($before, $after) {
    $used = paths_used_by_posts($after);
    foreach (paths_used_by_posts($before) as $path => $unused) {
        if (!isset($used[$path])) {
            remove_managed_image($path);
        }
    }
}

function remove_managed_image($path) {
    $path = safe_image_path($path);
    if (strpos($path, 'images/blog/') !== 0) {
        return;
    }
    $full = __DIR__ . '/' . $path;
    if (is_file($full)) {
        unlink($full);
    }
}

function layout_start($title) {
    echo '<!DOCTYPE html><html lang="ja"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<meta name="robots" content="noindex">';
    echo '<title>' . h($title) . '</title>';
    echo '<link rel="icon" href="images/sopo-logo.webp">';
    echo '<link rel="stylesheet" href="admin.css">';
    echo '</head><body>';
}

function layout_end() {
    echo '</body></html>';
}

function admin_bar() {
    echo '<header class="admin-bar">';
    echo '<div class="admin-bar__inner">';
    echo '<a class="admin-bar__brand" href="admin.php">';
    echo '<img src="images/sopo-logo.webp" alt="ほいくえん sopo">';
    echo '<span class="admin-bar__label">ブログ管理</span>';
    echo '</a>';
    echo '<nav class="admin-bar__nav" aria-label="管理メニュー">';
    echo '<a href="blog.html" target="_blank" rel="noopener noreferrer">ブログを見る';
    echo '<svg class="admin-bar__icon" viewBox="0 0 16 16" aria-hidden="true" focusable="false">';
    echo '<path fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" d="M6.2 3.2H3.6a1.4 1.4 0 0 0-1.4 1.4v7.4a1.4 1.4 0 0 0 1.4 1.4h7.4a1.4 1.4 0 0 0 1.4-1.4V9.6"/>';
    echo '<path fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" d="M9 2.4h4.6V7"/>';
    echo '<path fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" d="M13.3 2.7 7.2 8.8"/>';
    echo '</svg></a>';
    echo '<form method="post" action="admin.php">';
    echo '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
    echo '<input type="hidden" name="action" value="logout">';
    echo '<button type="submit">ログアウト</button>';
    echo '</form>';
    echo '</nav></div></header>';
}

function render_message() {
    $flash = take_flash();
    if ($flash !== '') {
        echo '<p class="admin-flash">' . h($flash) . '</p>';
    }
    if (!empty($_SESSION['form_error'])) {
        echo '<p class="admin-error">' . h($_SESSION['form_error']) . '</p>';
        unset($_SESSION['form_error']);
    }
}

function render_setup() {
    layout_start('管理パスワードの設定');
    echo '<main class="admin-main admin-login"><section class="admin-card">';
    echo '<h1>管理パスワードの設定</h1>';
    echo '<p class="admin-lead">ブログ記事を更新するためのパスワードを決めてください。この画面は最初の一度だけ表示されます。</p>';
    render_message();
    echo '<form method="post" action="admin.php">';
    echo '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
    echo '<input type="hidden" name="action" value="setup">';
    echo '<label for="password">パスワード（8文字以上）</label>';
    echo '<input id="password" name="password" type="password" required minlength="8" autocomplete="new-password">';
    echo '<label for="password_confirm">パスワード（確認）</label>';
    echo '<input id="password_confirm" name="password_confirm" type="password" required minlength="8" autocomplete="new-password">';
    echo '<div class="admin-actions"><button type="submit">設定してはじめる</button></div>';
    echo '</form></section></main>';
    layout_end();
}

function render_login() {
    layout_start('ブログ管理ログイン');
    echo '<main class="admin-main admin-login"><section class="admin-card">';
    echo '<h1>ブログ管理</h1>';
    echo '<p class="admin-lead">記事の追加と編集は、ログインした人だけが行えます。</p>';
    render_message();
    echo '<form method="post" action="admin.php">';
    echo '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
    echo '<input type="hidden" name="action" value="login">';
    echo '<label for="password">パスワード</label>';
    echo '<input id="password" name="password" type="password" required autocomplete="current-password">';
    echo '<div class="admin-actions"><button type="submit">ログイン</button></div>';
    echo '</form></section></main>';
    layout_end();
}

function format_post_date($iso) {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) $iso, $matches)) {
        return (string) $iso;
    }
    $date = DateTime::createFromFormat('!Y-m-d', $matches[0]);
    if (!$date) {
        return (string) $iso;
    }
    $weekdays = array('日', '月', '火', '水', '木', '金', '土');
    return (int) $date->format('n') . '月' . (int) $date->format('j') . '日（' . $weekdays[(int) $date->format('w')] . '）';
}

function format_month_label($key) {
    if (!preg_match('/^(\d{4})-(\d{2})$/', (string) $key, $matches)) {
        return '日付なし';
    }
    return (int) $matches[1] . '年' . (int) $matches[2] . '月';
}

function post_plain_text($body) {
    $text = str_replace("\r\n", "\n", (string) $body);
    $text = preg_replace('/!\[[^\]]*\]\([^)]*\)/', ' ', $text);
    $text = preg_replace('/@\[video\]\([^)]*\)/', ' ', $text);
    $text = preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', $text);
    if (!is_string($text)) {
        return '';
    }
    $collapsed = preg_replace('/\s+/u', ' ', $text);
    if (!is_string($collapsed)) {
        $collapsed = preg_replace('/\s+/', ' ', $text);
    }
    return trim(is_string($collapsed) ? $collapsed : '');
}

function post_excerpt($body, $max = 72) {
    $text = post_plain_text($body);
    if ($text === '') {
        return '';
    }
    if (function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > $max) {
        return mb_substr($text, 0, $max, 'UTF-8') . '…';
    }
    if (!function_exists('mb_strlen') && strlen($text) > $max) {
        return substr($text, 0, $max) . '…';
    }
    return $text;
}

function post_list_image($post) {
    $image = safe_image_path(isset($post['image']) ? $post['image'] : '');
    if ($image !== '') {
        return $image;
    }
    $body = isset($post['body']) ? (string) $post['body'] : '';
    if (preg_match('#images/blog/[A-Za-z0-9]+\.(?:jpg|jpeg|png|webp|gif)#i', $body, $matches)) {
        return safe_image_path($matches[0]);
    }
    return '';
}

function render_list() {
    $posts = load_posts();
    $total = count($posts);
    $publishedCount = 0;
    foreach ($posts as $post) {
        if (!empty($post['published'])) {
            $publishedCount++;
        }
    }
    $draftCount = $total - $publishedCount;
    $groups = array();
    foreach ($posts as $post) {
        $date = isset($post['date']) ? (string) $post['date'] : '';
        $key = preg_match('/^(\d{4})-(\d{2})/', $date, $matches) ? $matches[1] . '-' . $matches[2] : 'unknown';
        if (!isset($groups[$key])) {
            $groups[$key] = array();
        }
        $groups[$key][] = $post;
    }

    layout_start('記事一覧');
    admin_bar();
    echo '<main class="admin-main">';
    render_message();
    echo '<section class="admin-card admin-list">';
    echo '<div class="admin-toolbar">';
    echo '<div class="admin-toolbar__text">';
    echo '<h1>記事一覧</h1>';
    if ($total > 0) {
        echo '<p class="admin-summary">';
        echo '<span>' . $total . '件</span>';
        echo '<span>公開 ' . $publishedCount . '</span>';
        echo '<span>下書き ' . $draftCount . '</span>';
        echo '<span>新しい順</span>';
        echo '</p>';
    }
    echo '</div>';
    echo '<a class="admin-button" href="admin.php?action=edit">新しい記事</a>';
    echo '</div>';

    if ($total === 0) {
        echo '<p class="admin-empty">まだ記事がありません。</p>';
    } else {
        echo '<div class="admin-filters" role="group" aria-label="表示する記事">';
        echo '<button type="button" class="is-active" data-filter="all" aria-pressed="true">すべて<span>' . $total . '</span></button>';
        echo '<button type="button" data-filter="public" aria-pressed="false">公開<span>' . $publishedCount . '</span></button>';
        echo '<button type="button" data-filter="draft" aria-pressed="false">下書き<span>' . $draftCount . '</span></button>';
        echo '</div>';
        echo '<p class="admin-filter-empty" id="filter-empty" hidden>該当する記事はありません。</p>';
        echo '<div class="admin-months">';
        foreach ($groups as $key => $group) {
            echo '<section class="admin-month-group">';
            echo '<h2 class="admin-month">' . h(format_month_label($key)) . '<span>' . count($group) . '件</span></h2>';
            echo '<ul class="admin-posts">';
            foreach ($group as $post) {
                $public = !empty($post['published']);
                $title = isset($post['title']) && $post['title'] !== '' ? $post['title'] : '（無題）';
                $date = isset($post['date']) ? (string) $post['date'] : '';
                $thumb = post_list_image($post);
                $excerpt = post_excerpt(isset($post['body']) ? $post['body'] : '');
                $editUrl = 'admin.php?action=edit&id=' . rawurlencode(isset($post['id']) ? $post['id'] : '');
                echo '<li class="admin-post" data-status="' . ($public ? 'public' : 'draft') . '">';
                echo '<a class="admin-post__media" href="' . h($editUrl) . '" tabindex="-1" aria-hidden="true">';
                if ($thumb !== '') {
                    echo '<img src="' . h($thumb) . '" alt="">';
                } else {
                    echo '<span class="admin-post__placeholder">sopo</span>';
                }
                echo '</a>';
                echo '<div class="admin-post__main">';
                echo '<div class="admin-post__meta">';
                echo '<time datetime="' . h($date) . '">' . h(format_post_date($date)) . '</time>';
                echo '<span class="admin-status ' . ($public ? 'is-public' : 'is-draft') . '">' . ($public ? '公開中' : '下書き') . '</span>';
                if ($public) {
                    echo '<a class="admin-post__view" href="blog.html#' . h(isset($post['id']) ? $post['id'] : '') . '" target="_blank" rel="noopener noreferrer">公開ページ</a>';
                }
                echo '</div>';
                echo '<h3 class="admin-post__title"><a href="' . h($editUrl) . '">' . h($title) . '</a></h3>';
                if ($excerpt !== '') {
                    echo '<p class="admin-post__excerpt">' . h($excerpt) . '</p>';
                } else {
                    echo '<p class="admin-post__excerpt is-muted">写真・動画の記事</p>';
                }
                echo '</div>';
                echo '<div class="admin-post__actions">';
                echo '<a class="admin-button secondary" href="' . h($editUrl) . '">編集</a>';
                echo '<form method="post" action="admin.php" onsubmit="return confirm(\'この記事を削除しますか？\');">';
                echo '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
                echo '<input type="hidden" name="action" value="delete">';
                echo '<input type="hidden" name="id" value="' . h(isset($post['id']) ? $post['id'] : '') . '">';
                echo '<button class="danger" type="submit">削除</button>';
                echo '</form>';
                echo '</div></li>';
            }
            echo '</ul></section>';
        }
        echo '</div>';
        echo '<script>';
        echo '(function () {';
        echo 'var buttons = document.querySelectorAll("[data-filter]");';
        echo 'var items = document.querySelectorAll(".admin-post");';
        echo 'var groups = document.querySelectorAll(".admin-month-group");';
        echo 'var empty = document.getElementById("filter-empty");';
        echo 'buttons.forEach(function (button) {';
        echo 'button.addEventListener("click", function () {';
        echo 'var filter = button.getAttribute("data-filter");';
        echo 'buttons.forEach(function (item) {';
        echo 'var on = item === button;';
        echo 'item.classList.toggle("is-active", on);';
        echo 'item.setAttribute("aria-pressed", on ? "true" : "false");';
        echo '});';
        echo 'items.forEach(function (post) {';
        echo 'post.hidden = filter !== "all" && post.getAttribute("data-status") !== filter;';
        echo '});';
        echo 'var shown = 0;';
        echo 'groups.forEach(function (group) {';
        echo 'var visible = group.querySelectorAll(".admin-post:not([hidden])").length;';
        echo 'group.hidden = visible === 0;';
        echo 'var count = group.querySelector(".admin-month span");';
        echo 'if (count) { count.textContent = visible + "件"; }';
        echo 'shown += visible;';
        echo '});';
        echo 'if (empty) { empty.hidden = shown !== 0; }';
        echo '});';
        echo '});';
        echo '})();';
        echo '</script>';
    }
    echo '</section></main>';
    layout_end();
}

function editor_icon($name) {
    if ($name === 'video') {
        return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><rect x="3" y="6" width="13" height="12" rx="2" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M16 10.5 21 8v8l-5-2.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>';
    }
    return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><rect x="3" y="5" width="18" height="14" rx="2" fill="none" stroke="currentColor" stroke-width="1.8"/><circle cx="9" cy="10" r="1.6" fill="currentColor"/><path d="M4.5 17.5 9 13l3.2 3.2L15 13.5 19.5 17.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>';
}

function render_edit($post) {
    $isNew = empty($post['id']);
    $published = !isset($post['published']) || !empty($post['published']);
    $image = safe_image_path(isset($post['image']) ? $post['image'] : '');
    $uploadLimit = upload_limit_label();
    layout_start($isNew ? '新しい記事' : '記事を編集');
    admin_bar();
    echo '<main class="admin-main admin-main--editor">';
    render_message();
    echo '<a class="admin-back" href="admin.php">← 一覧へ戻る</a>';
    echo '<section class="admin-card admin-form-card">';
    echo '<h1>記事</h1>';
    echo '<form class="admin-form" method="post" action="admin.php" enctype="multipart/form-data">';
    echo '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
    echo '<input type="hidden" name="action" value="save">';
    echo '<input type="hidden" name="id" value="' . h(isset($post['id']) ? $post['id'] : '') . '">';
    echo '<input type="hidden" name="remove_image" id="remove-image" value="0">';

    echo '<div class="admin-field">';
    echo '<div class="admin-field__head"><label for="title">タイトル</label><span class="admin-required">必須</span></div>';
    echo '<input id="title" name="title" type="text" required maxlength="120" value="' . h(isset($post['title']) ? $post['title'] : '') . '">';
    echo '</div>';

    echo '<div class="admin-field">';
    echo '<div class="admin-field__head"><label for="image">一覧に表示される画像</label></div>';
    echo '<div class="admin-image-picker">';
    echo '<div class="admin-image-stage">';
    echo '<label class="admin-image-frame' . ($image !== '' ? ' has-image' : '') . '" id="image-frame" for="image">';
    echo '<img class="admin-image-preview" alt=""' . ($image !== '' ? ' src="' . h($image) . '"' : ' hidden') . '>';
    echo '<span class="admin-image-placeholder">' . editor_icon('image') . '</span>';
    echo '</label>';
    echo '<button class="admin-image-clear" id="image-clear" type="button" aria-label="画像を外す"' . ($image !== '' ? '' : ' hidden') . '>×</button>';
    echo '</div>';
    echo '<input class="admin-file-input" id="image" name="image" type="file" accept="image/jpeg,image/png,image/webp,image/gif,.jpg,.jpeg,.png,.webp,.gif">';
    echo '</div>';
    echo '<p class="admin-image-caption">クリックするとファイル選択できます</p>';
    echo '<p class="admin-help">JPG、PNG、WEBP、GIF。' . h($uploadLimit) . 'まで。記事一覧と記事の先頭に表示されます。</p>';
    echo '</div>';

    echo '<div class="admin-field">';
    echo '<div class="admin-field__head"><label for="date">日付</label><span class="admin-required">必須</span></div>';
    echo '<input id="date" name="date" type="date" required value="' . h(isset($post['date']) ? $post['date'] : date('Y-m-d')) . '">';
    echo '</div>';

    echo '<div class="admin-field">';
    echo '<div class="admin-field__head"><label for="body-editor">本文</label><span class="admin-required">必須</span></div>';
    echo '<div class="admin-editor-box">';
    echo '<div class="admin-editor-toolbar" role="toolbar" aria-label="本文への挿入">';
    echo '<label class="admin-editor-tool" id="insert-image" for="body-image">' . editor_icon('image') . '<span class="admin-editor-tool__text">写真</span></label>';
    echo '<label class="admin-editor-tool" id="insert-video" for="body-video">' . editor_icon('video') . '<span class="admin-editor-tool__text">動画</span></label>';
    echo '<input class="admin-file-input" id="body-image" type="file" accept="image/jpeg,image/png,image/webp,image/gif,.jpg,.jpeg,.png,.webp,.gif">';
    echo '<input class="admin-file-input" id="body-video" type="file" accept="video/mp4,video/webm,video/quicktime,.mp4,.webm,.mov">';
    echo '</div>';
    echo '<div id="body-editor" class="admin-editor" contenteditable="true" role="textbox" aria-multiline="true" data-placeholder="ここに入力します"></div>';
    echo '</div>';
    echo '<textarea id="body" name="body" hidden>' . h(isset($post['body']) ? $post['body'] : '') . '</textarea>';
    echo '<p class="admin-help">写真は JPG・PNG・WEBP・GIF（' . h($uploadLimit) . 'まで）、動画は MP4・WEBM・MOV（' . h($uploadLimit) . 'まで）です。リンクは [施設概要](place.html) のように書きます。</p>';
    echo '</div>';

    echo '<hr class="admin-divider">';
    echo '<div class="admin-field">';
    echo '<div class="admin-field__head"><label for="published">公開設定</label></div>';
    echo '<select id="published" name="published">';
    echo '<option value="0"' . ($published ? '' : ' selected') . '>下書き</option>';
    echo '<option value="1"' . ($published ? ' selected' : '') . '>公開</option>';
    echo '</select>';
    echo '</div>';
    echo '<button class="admin-submit" type="submit">投稿する</button>';
    echo '</form>';

    if (!$isNew) {
        echo '<form class="admin-delete-form" method="post" action="admin.php" onsubmit="return confirm(\'この記事を削除しますか？\');">';
        echo '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
        echo '<input type="hidden" name="action" value="delete">';
        echo '<input type="hidden" name="id" value="' . h($post['id']) . '">';
        echo '<button class="admin-delete" type="submit">削除</button>';
        echo '</form>';
    }

    echo '</section>';
    echo '<div class="admin-modal" id="publish-modal" hidden>';
    echo '<div class="admin-modal__backdrop" data-close-modal></div>';
    echo '<div class="admin-modal__panel" role="dialog" aria-modal="true" aria-labelledby="publish-modal-title">';
    echo '<p id="publish-modal-title">コンテンツを公開します。よろしいですか？</p>';
    echo '<div class="admin-modal__actions">';
    echo '<button class="secondary" type="button" data-close-modal>キャンセル</button>';
    echo '<button type="button" id="publish-confirm">投稿する</button>';
    echo '</div></div></div>';
    echo '</main>';
    echo '<script src="admin-editor.js"></script>';
    layout_end();
}

$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
$action = '';
if ($method === 'POST') {
    $action = isset($_POST['action']) ? (string) $_POST['action'] : '';
    check_csrf();
} else {
    $action = isset($_GET['action']) ? (string) $_GET['action'] : '';
}

if ($action === 'logout' && $method === 'POST') {
    $_SESSION = array();
    session_destroy();
    session_start();
    flash('ログアウトしました。');
    header('Location: admin.php');
    exit;
}

if (!password_is_set()) {
    if ($method === 'POST' && $action === 'setup') {
        $password = isset($_POST['password']) ? (string) $_POST['password'] : '';
        $confirm = isset($_POST['password_confirm']) ? (string) $_POST['password_confirm'] : '';
        if (strlen($password) < 8) {
            $_SESSION['form_error'] = 'パスワードは8文字以上にしてください。';
        } elseif (!hash_equals($password, $confirm)) {
            $_SESSION['form_error'] = '確認用のパスワードが一致しません。';
        } elseif (password_is_set()) {
            $_SESSION['form_error'] = 'パスワードは設定済みです。';
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            if (write_file(CONFIG_FILE, guarded_php(var_export($hash, true)))) {
                session_regenerate_id(true);
                $_SESSION['blog_admin'] = true;
                flash('パスワードを設定しました。');
                header('Location: admin.php');
                exit;
            }
            $_SESSION['form_error'] = 'パスワードを保存できませんでした。data フォルダの書き込み権限を確認してください。';
        }
    }
    render_setup();
    exit;
}

if ($method === 'POST' && $action === 'login') {
    if (login_blocked()) {
        $_SESSION['form_error'] = 'しばらく待ってから、もう一度ログインしてください。';
    } else {
        $password = isset($_POST['password']) ? (string) $_POST['password'] : '';
        $hash = password_hash_value();
        if ($hash !== '' && password_verify($password, $hash)) {
            clear_login_failure();
            session_regenerate_id(true);
            $_SESSION['blog_admin'] = true;
            header('Location: admin.php');
            exit;
        }
        record_login_failure();
        $_SESSION['form_error'] = 'パスワードが違います。';
    }
    render_login();
    exit;
}

if (!logged_in()) {
    render_login();
    exit;
}

if ($method === 'POST' && $action === 'upload-media') {
    header('Content-Type: application/json; charset=UTF-8');
    list($url, $error) = store_media(isset($_FILES['file']) ? $_FILES['file'] : array());
    if ($error !== '') {
        echo json_encode(array('error' => $error), JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode(array('url' => $url), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method === 'POST' && $action === 'delete') {
    $id = isset($_POST['id']) ? (string) $_POST['id'] : '';
    $posts = load_posts();
    $index = find_post($posts, $id);
    if ($index >= 0) {
        $original = $posts;
        array_splice($posts, $index, 1);
        if (!save_posts($posts)) {
            $_SESSION['form_error'] = '削除を保存できませんでした。';
        } else {
            release_unused_media($original, $posts);
            flash('記事を削除しました。');
        }
    }
    header('Location: admin.php');
    exit;
}

if ($method === 'POST' && $action === 'save') {
    $posts = load_posts();
    $id = isset($_POST['id']) ? (string) $_POST['id'] : '';
    $index = $id === '' ? -1 : find_post($posts, $id);
    $current = $index >= 0 ? $posts[$index] : array();
    $title = safe_text(isset($_POST['title']) ? $_POST['title'] : '', 120);
    $date = isset($_POST['date']) ? (string) $_POST['date'] : '';
    $body = safe_text(isset($_POST['body']) ? $_POST['body'] : '', 20000);
    $removeImage = isset($_POST['remove_image']) && (string) $_POST['remove_image'] === '1';
    $keptImage = $removeImage ? '' : safe_image_path(isset($current['image']) ? $current['image'] : '');
    if ($title === '' || $body === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $_SESSION['form_error'] = 'タイトル、日付、本文を確認してください。';
        $_SESSION['draft'] = array(
            'id' => $id,
            'title' => $title,
            'date' => $date,
            'body' => $body,
            'image' => $keptImage,
            'published' => !empty($_POST['published']),
        );
        header('Location: admin.php?action=edit' . ($id !== '' ? '&id=' . rawurlencode($id) : ''));
        exit;
    }
    list($uploaded, $uploadError) = store_upload(isset($_FILES['image']) ? $_FILES['image'] : array());
    if ($uploadError !== '') {
        $_SESSION['form_error'] = $uploadError;
        $_SESSION['draft'] = array(
            'id' => $id,
            'title' => $title,
            'date' => $date,
            'body' => $body,
            'image' => isset($current['image']) ? $current['image'] : '',
            'published' => !empty($_POST['published']),
        );
        header('Location: admin.php?action=edit' . ($id !== '' ? '&id=' . rawurlencode($id) : ''));
        exit;
    }
    $image = $uploaded !== '' ? $uploaded : $keptImage;
    $original = $posts;
    $post = array(
        'id' => $index >= 0 ? $current['id'] : 'p' . bin2hex(random_bytes(4)),
        'title' => $title,
        'date' => $date,
        'body' => $body,
        'image' => $image,
        'published' => !empty($_POST['published']),
        'created' => isset($current['created']) ? (int) $current['created'] : (int) round(microtime(true) * 1000),
    );
    if ($index >= 0) {
        $posts[$index] = $post;
    } else {
        $posts[] = $post;
    }
    if (!save_posts($posts)) {
        $_SESSION['form_error'] = '記事を保存できませんでした。data フォルダの書き込み権限を確認してください。';
    } else {
        release_unused_media($original, $posts);
        flash($post['published'] ? '記事を公開しました。' : '下書きで保存しました。');
    }
    header('Location: admin.php');
    exit;
}

if ($action === 'edit') {
    $id = isset($_GET['id']) ? (string) $_GET['id'] : '';
    $post = array();
    if (!empty($_SESSION['draft']) && is_array($_SESSION['draft'])) {
        $post = $_SESSION['draft'];
        unset($_SESSION['draft']);
    } elseif ($id !== '') {
        $posts = load_posts();
        $index = find_post($posts, $id);
        if ($index < 0) {
            flash('記事が見つかりません。');
            header('Location: admin.php');
            exit;
        }
        $post = $posts[$index];
    }
    render_edit($post);
    exit;
}

render_list();

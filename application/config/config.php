<?php
defined('BASEPATH') or exit('No direct script access allowed');

/*
|--------------------------------------------------------------------------
| Base Site URL
|--------------------------------------------------------------------------
*/
// Ưu tiên APP_URL trong file .env, ví dụ APP_URL="https://pass-sach.42web.io/".
// HTTP_HOST do trình duyệt gửi lên nên có thể bị giả (Host header injection),
// chỉ dùng để tự đoán khi chưa khai báo APP_URL.
$is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
         || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
         || (isset($_SERVER['HTTP_X_FORWARDED_SSL']) && $_SERVER['HTTP_X_FORWARDED_SSL'] === 'on')
         || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443);

$app_url = isset($_ENV['APP_URL']) ? $_ENV['APP_URL'] : (string) getenv('APP_URL');

if ($app_url !== '') {
    $config['base_url'] = rtrim($app_url, '/') . '/';
    $is_https = $is_https || stripos($app_url, 'https://') === 0;
} elseif (isset($_SERVER['HTTP_HOST']) && preg_match('/^[a-z0-9.-]+(:\d{1,5})?$/i', $_SERVER['HTTP_HOST'])) {
    // Tự động kích hoạt HTTPS nếu không phải localhost để tránh lỗi Mixed Content trên các hosting chạy proxy SSL
    $host_name    = preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST']);
    $is_localhost = ($host_name === 'localhost' || $host_name === '127.0.0.1' || strpos($host_name, '192.168.') === 0);
    $is_https     = $is_https || !$is_localhost;
    $base_url     = ($is_https ? "https" : "http") . "://" . $_SERVER['HTTP_HOST'];
    $base_url    .= str_replace(basename($_SERVER['SCRIPT_NAME']), "", $_SERVER['SCRIPT_NAME']);
    $config['base_url'] = str_replace(' ', '%20', $base_url);
} else {
    $config['base_url'] = 'http://localhost/PHP_CodeIgniter_TradingDocument/';
}


/*
|--------------------------------------------------------------------------
| Index File
|--------------------------------------------------------------------------
*/
$config['index_page'] = '';  // Rỗng khi dùng .htaccess

/*
|--------------------------------------------------------------------------
| URI PROTOCOL
|--------------------------------------------------------------------------
*/
$config['uri_protocol'] = 'PATH_INFO';

/*
|--------------------------------------------------------------------------
| Default Language
|--------------------------------------------------------------------------
*/
$config['language'] = 'english';

/*
|--------------------------------------------------------------------------
| Default Character Set
|--------------------------------------------------------------------------
*/
$config['charset'] = 'UTF-8';

/*
|--------------------------------------------------------------------------
| Enable/Disable System Hooks
|--------------------------------------------------------------------------
*/
$config['enable_hooks'] = FALSE;

/*
|--------------------------------------------------------------------------
| Class Extension Prefix
|--------------------------------------------------------------------------
*/
$config['subclass_prefix'] = 'MY_';

/*
|--------------------------------------------------------------------------
| Composer auto-loading
|--------------------------------------------------------------------------
*/
$config['composer_autoload'] = FALSE;

/*
|--------------------------------------------------------------------------
| Allowed URL Characters
|--------------------------------------------------------------------------
*/
$config['permitted_uri_chars'] = 'a-z 0-9~%.:_\-';

/*
|--------------------------------------------------------------------------
| Enable Query Strings
|--------------------------------------------------------------------------
*/
$config['allow_get_array']         = TRUE;
$config['enable_query_strings']    = FALSE;
$config['controller_trigger']      = 'c';
$config['function_trigger']        = 'm';
$config['directory_trigger']       = 'd';

/*
|--------------------------------------------------------------------------
| Error Logging Threshold
|--------------------------------------------------------------------------
| Bật level 4 (ALL) để debug, sau đó đặt lại 1
*/
$config['log_threshold'] = 1;
$config['log_path'] = APPPATH . 'logs/';
$config['log_file_extension'] = '';
$config['log_file_permissions'] = 0644;
$config['log_date_format'] = 'Y-m-d H:i:s';

/*
|--------------------------------------------------------------------------
| Cache Directory Path
|--------------------------------------------------------------------------
*/
$config['cache_path'] = '';
$config['cache_query_string'] = FALSE;
$config['uncacheable_methods'] = array('POST');

/*
|--------------------------------------------------------------------------
| Encryption Key
|--------------------------------------------------------------------------
| FIX #B: Đọc từ biến môi trường thay vì hardcode để bảo mật hơn.
*/
// Không để khóa dự phòng trong code: repo công khai thì ai cũng đọc được khóa đó.
$config['encryption_key'] = isset($_ENV['APP_SECRET_KEY']) ? $_ENV['APP_SECRET_KEY'] : (string) getenv('APP_SECRET_KEY');

/*
|--------------------------------------------------------------------------
| Session Variables
|--------------------------------------------------------------------------
*/
$config['sess_driver']            = 'files';
$config['sess_cookie_name']       = 'ci_session';
$config['sess_expiration']        = 7200;
$config['sess_save_path']         = NULL;
$config['sess_match_ip']          = FALSE;
$config['sess_time_to_update']    = 300;
$config['sess_regenerate_destroy'] = FALSE; // Lúc đăng nhập đã đổi ID và hủy session cũ, xem MY_Controller::start_user_session()
$config['sess_samesite']          = 'Lax';

/*
|--------------------------------------------------------------------------
| Cookie Related Variables
|--------------------------------------------------------------------------
*/
$config['cookie_prefix']   = '';
$config['cookie_domain']   = '';
$config['cookie_path']     = '/';
$config['cookie_secure']   = $is_https; // Cookie chỉ đi qua HTTPS khi site chạy HTTPS
$config['cookie_httponly'] = TRUE;      // JavaScript không đọc được cookie
$config['cookie_samesite'] = 'Lax';

/*
|--------------------------------------------------------------------------
| Cross Site Request Forgery
|--------------------------------------------------------------------------
| FIX #A: Bật CSRF protection cho mọi form và mọi lệnh AJAX dạng POST.
| CSRF của CodeIgniter chỉ kiểm tra POST, nên thao tác làm thay đổi dữ liệu
| không được chạy bằng GET (xem $post_only trong từng controller).
*/
$config['csrf_protection']   = TRUE;
$config['csrf_token_name']   = 'csrf_token';
$config['csrf_cookie_name']  = 'csrf_cookie';
$config['csrf_expire']       = 7200;
// Giữ một token cho cả phiên. Nếu đổi token sau mỗi POST thì các lệnh AJAX gọi liên tiếp sẽ bị 403,
// đó là lý do trước đây phải tắt CSRF cho gần hết các URL AJAX.
$config['csrf_regenerate']   = FALSE;
// Chỉ REST API được bỏ qua ở đây, vì nó tự kiểm tra header X-CSRF-Token (xem Api::_require_write()).
$config['csrf_exclude_uris'] = ['api/.*'];

/*
|--------------------------------------------------------------------------
| Output Compression
|--------------------------------------------------------------------------
*/
$config['compress_output'] = FALSE;

/*
|--------------------------------------------------------------------------
| Master Time Reference
|--------------------------------------------------------------------------
*/
$config['time_reference'] = 'local';

/*
|--------------------------------------------------------------------------
| Rewrite PHP Short Tags
|--------------------------------------------------------------------------
*/
$config['rewrite_short_tags'] = FALSE;

/*
|--------------------------------------------------------------------------
| Reverse Proxy IPs
|--------------------------------------------------------------------------
*/
$config['proxy_ips'] = '';

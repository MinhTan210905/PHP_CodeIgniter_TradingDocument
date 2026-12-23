<?php
defined('BASEPATH') OR exit('No direct script access allowed');

if (!function_exists('env_value')) {
    /**
     * Đọc một biến trong file .env (index.php đã nạp sẵn).
     * Giá trị mẫu dạng "your_..." trong .env.example được xem như chưa cấu hình.
     */
    function env_value($name, $default = '') {
        $value = isset($_ENV[$name]) ? $_ENV[$name] : getenv($name);
        if ($value === FALSE || $value === '' || strpos($value, 'your_') === 0) {
            return $default;
        }
        return $value;
    }
}

if (!function_exists('js_arg')) {
    /**
     * In một chuỗi làm tham số JavaScript bên trong thuộc tính HTML, ví dụ:
     *   onclick="openDirectChat(5, <?= js_arg($name) ?>)"
     *
     * Chỉ dùng htmlspecialchars() ở đây là KHÔNG đủ: trình duyệt giải mã &#039; về dấu '
     * trước khi chạy onclick, nên tên chứa dấu ' vẫn thoát ra khỏi chuỗi và chạy được code.
     * json_encode với các cờ HEX biến ' " < > & thành \u0027... an toàn ở cả hai lớp.
     */
    function js_arg($value) {
        $json = json_encode((string) $value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
        return htmlspecialchars($json, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('password_problem')) {
    /**
     * Quy tắc mật khẩu dùng chung cho đăng ký, đổi, đặt lại và admin đặt hộ.
     * @return string|null  Câu báo lỗi, hoặc NULL nếu mật khẩu đạt.
     */
    function password_problem($password) {
        if (!is_string($password) || strlen($password) < 8) {
            return 'Mật khẩu phải dài ít nhất 8 ký tự!';
        }
        if (strlen($password) > 72) {
            return 'Mật khẩu tối đa 72 ký tự!'; // bcrypt bỏ qua mọi thứ sau byte thứ 72
        }
        if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/[0-9]/', $password)) {
            return 'Mật khẩu phải chứa cả chữ cái và số để đảm bảo an toàn!';
        }
        if (in_array(strtolower($password), ['password1', 'password123', '12345678a', 'a12345678', 'abc12345', 'abcd1234', 'qwerty123', 'hcmue123', 'hcmue2026'], TRUE)) {
            return 'Mật khẩu này quá phổ biến, rất dễ bị đoán. Vui lòng chọn mật khẩu khác!';
        }
        return NULL;
    }
}

if (!function_exists('http_json')) {
    /**
     * Gọi một API bên ngoài qua HTTPS và luôn kiểm tra chứng chỉ của máy chủ.
     * Nếu tắt kiểm tra (CURLOPT_SSL_VERIFYPEER = false), kẻ đứng giữa đường truyền có thể
     * giả làm PayOS để báo "đã thanh toán", hoặc đọc trộm API key.
     *
     * @return array ['ok' => bool, 'status' => int, 'data' => array|null, 'raw' => string, 'error' => string]
     */
    function http_json($method, $url, array $headers = [], $body = NULL, $timeout = 15) {
        $ch = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => TRUE,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => array_merge(['Content-Type: application/json'], $headers),
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_FOLLOWLOCATION => FALSE,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => TRUE,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
        ];
        if ($body !== NULL) {
            $options[CURLOPT_POSTFIELDS] = json_encode($body);
        }
        // Máy nào báo lỗi "unable to get local issuer certificate" thì trỏ tới file cacert.pem
        // trong .env, đừng tắt kiểm tra chứng chỉ.
        $ca_file = env_value('CURL_CA_BUNDLE');
        if ($ca_file !== '') {
            $options[CURLOPT_CAINFO] = $ca_file;
        }
        curl_setopt_array($ch, $options);

        $raw    = curl_exec($ch);
        $error  = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $data = is_string($raw) ? json_decode($raw, TRUE) : NULL;
        return [
            'ok'     => $error === '' && is_array($data),
            'status' => $status,
            'data'   => is_array($data) ? $data : NULL,
            'raw'    => (string) $raw,
            'error'  => $error,
        ];
    }
}

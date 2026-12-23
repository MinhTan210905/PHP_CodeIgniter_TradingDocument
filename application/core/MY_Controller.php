<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Controller gốc: mọi trang đều đi qua đây trước.
 *  1. Gắn các header bảo mật
 *  2. Chặn thao tác thay đổi dữ liệu nếu không gửi bằng POST
 *  3. Đối chiếu session với database: bị chặn, bị xóa, đổi mật khẩu, đổi quyền đều có hiệu lực ngay
 *
 * @property CI_Session $session
 * @property CI_Input $input
 * @property CI_DB_query_builder $db
 * @property CI_Router $router
 * @property CI_URI $uri
 * @property CI_Output $output
 */
class MY_Controller extends CI_Controller {

    /**
     * Tên các hàm (viết thường) chỉ được chạy bằng POST. CodeIgniter chỉ kiểm tra CSRF token với POST,
     * nên nếu để chạy bằng GET thì chỉ cần lừa admin bấm một link là xong.
     */
    protected $post_only = [];

    public function __construct() {
        parent::__construct();
        $this->send_security_headers();

        // strtolower: PHP không phân biệt hoa thường tên hàm, /admin/Ban_User/5 vẫn chạy ban_user()
        if (in_array(strtolower($this->router->method), $this->post_only, TRUE)
            && $this->input->method() !== 'post') {
            show_error('Thao tác này phải được thực hiện bằng nút bấm trên trang web.', 405, 'Không hợp lệ');
        }

        $this->refresh_login();
    }

    /** Đăng nhập: đổi ID phiên (chống session fixation) rồi mới ghi thông tin vào session. */
    protected function start_user_session(array $user) {
        $this->session->sess_regenerate(TRUE);
        $this->session->set_userdata([
            'user_id'   => $user['id'],
            'username'  => $user['username'],
            'full_name' => $user['full_name'],
            'avatar'    => $user['avatar'],
            'role'      => $user['role'],
            'auth_sig'  => $this->auth_signature($user['password']),
            'logged_in' => TRUE,
        ]);
    }

    /** Dấu vết của mật khẩu hiện tại. Đổi mật khẩu thì dấu vết đổi, mọi thiết bị khác tự đăng xuất. */
    protected function auth_signature($password_hash) {
        return hash('sha256', $password_hash);
    }

    protected function json($data, $status = 200) {
        $this->output->set_status_header($status)
                     ->set_content_type('application/json', 'utf-8')
                     ->set_output(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function refresh_login() {
        if (!$this->session->userdata('logged_in')) {
            return;
        }
        $user = $this->db->select('id, role, is_banned, password')
                         ->where('id', (int) $this->session->userdata('user_id'))
                         ->get('users')->row_array();

        if ($user && !empty($user['is_banned'])) {
            $this->end_login('Tài khoản của bạn đã bị chặn! Vui lòng liên hệ Admin để biết thêm.');
        }
        if (!$user || !hash_equals($this->auth_signature($user['password']), (string) $this->session->userdata('auth_sig'))) {
            $this->end_login('Phiên đăng nhập đã hết hiệu lực. Vui lòng đăng nhập lại.');
        }
        // Quyền lấy từ database mỗi lần, không tin bản cũ trong session: hạ quyền admin là mất quyền ngay
        if ($user['role'] !== $this->session->userdata('role')) {
            $this->session->set_userdata('role', $user['role']);
        }
    }

    private function end_login($message) {
        $this->session->unset_userdata(['user_id', 'username', 'full_name', 'avatar', 'role', 'auth_sig', 'api_token', 'logged_in']);

        if ($this->input->is_ajax_request() || strtolower($this->router->class) === 'api') {
            $this->json(['status' => 'error', 'message' => $message], 403);
            $this->output->_display();
            exit;
        }
        $this->session->set_flashdata('error', $message);
        redirect('auth');
    }

    private function send_security_headers() {
        $this->output->set_header('X-Content-Type-Options: nosniff');
        $this->output->set_header('X-Frame-Options: SAMEORIGIN');
        $this->output->set_header('Referrer-Policy: strict-origin-when-cross-origin');
        $this->output->set_header('Permissions-Policy: camera=(self), microphone=(), geolocation=()');
        $this->output->set_header("Content-Security-Policy: object-src 'none'; base-uri 'self'; frame-ancestors 'self'");
        if (is_https()) {
            $this->output->set_header('Strict-Transport-Security: max-age=15552000');
        }
    }
}

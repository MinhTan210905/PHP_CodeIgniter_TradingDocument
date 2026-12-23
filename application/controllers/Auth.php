<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Trang đăng nhập, đăng ký, quên mật khẩu. Toàn bộ quy tắc nằm ở libraries/Account_service.php.
 *
 * @property CI_Session $session
 * @property CI_Input $input
 * @property Account_service $account_service
 */
class Auth extends MY_Controller {

    protected $post_only = [
        'login_post', 'register_post', 'verify_otp_post', 'resend_otp', 'logout',
        'forgot_password_post', 'verify_forgot_password_post', 'reset_password_post',
    ];

    public function __construct() {
        parent::__construct();
        $this->load->library('account_service');
        $this->load->helper('form');
    }

    // Trang đăng nhập
    public function index() {
        if ($this->session->userdata('user_id')) {
            redirect('trade');
        }
        $this->load->view('auth/login');
    }

    // Xử lý đăng nhập
    public function login_post() {
        $result = $this->account_service->check_login($this->input->post('email'), $this->input->post('password'));
        if ($result['ok']) {
            $this->start_user_session($result['user']);
        }

        if ($this->input->is_ajax_request()) {
            $this->json($result['ok']
                ? ['status' => 'success', 'redirect' => site_url('trade')]
                : [
                    'status'    => 'error',
                    'message'   => $result['message'],
                    'csrf_name' => $this->security->get_csrf_token_name(),
                    'csrf_hash' => $this->security->get_csrf_hash(),
                ]);
            return;
        }
        $this->finish($result, 'trade', 'auth', FALSE);
    }

    // Trang đăng ký
    public function register() {
        if ($this->session->userdata('user_id')) {
            redirect('trade');
        }
        $this->load->view('auth/register');
    }

    // Xử lý đăng ký
    public function register_post() {
        $result = $this->account_service->start_registration([
            'email'            => $this->input->post('email', TRUE),
            'username'         => $this->input->post('username', TRUE),
            'full_name'        => $this->input->post('full_name', TRUE),
            'phone'            => $this->input->post('phone', TRUE),
            'password'         => $this->input->post('password'),
            'confirm_password' => $this->input->post('confirm_password'),
        ]);
        $this->finish($result, 'auth/verify_otp', 'auth/register');
    }

    // Trang nhập mã OTP
    public function verify_otp() {
        if (!$this->session->userdata('pending_reg')) {
            redirect('auth/register');
        }
        $this->load->view('auth/verify_otp');
    }

    // Xử lý xác nhận OTP
    public function verify_otp_post() {
        $result = $this->account_service->finish_registration($this->input->post('otp'));
        $still_pending = (bool) $this->session->userdata('pending_reg');
        $this->finish($result, 'auth', $still_pending ? 'auth/verify_otp' : 'auth/register');
    }

    // Gửi lại mã OTP
    public function resend_otp() {
        $result = $this->account_service->resend_registration_otp();
        $this->finish($result, 'auth/verify_otp', $this->session->userdata('pending_reg') ? 'auth/verify_otp' : 'auth/register');
    }

    // Đăng xuất
    public function logout() {
        $this->session->sess_destroy();
        redirect('auth');
    }

    // ==========================================
    // KHÔI PHỤC MẬT KHẨU
    // ==========================================

    public function forgot_password() {
        if ($this->session->userdata('logged_in')) {
            redirect('trade');
        }
        $this->load->view('auth/forgot_password');
    }

    public function forgot_password_post() {
        $result = $this->account_service->start_password_reset($this->input->post('email', TRUE));
        $this->finish($result, 'auth/verify_forgot_password', 'auth/forgot_password');
    }

    public function verify_forgot_password() {
        if (!$this->session->userdata('forgot_pass')) {
            redirect('auth/forgot_password');
        }
        $this->load->view('auth/verify_forgot_password');
    }

    public function verify_forgot_password_post() {
        $result = $this->account_service->check_reset_otp($this->input->post('otp'));
        $still_pending = (bool) $this->session->userdata('forgot_pass');
        $this->finish($result, 'auth/reset_password', $still_pending ? 'auth/verify_forgot_password' : 'auth/forgot_password', FALSE);
    }

    public function reset_password() {
        if (!$this->account_service->can_reset_password()) {
            redirect('auth/forgot_password');
        }
        $this->load->view('auth/reset_password');
    }

    public function reset_password_post() {
        $result = $this->account_service->finish_password_reset($this->input->post('password'), $this->input->post('confirm_password'));
        $this->finish($result, 'auth/login', $this->account_service->can_reset_password() ? 'auth/reset_password' : 'auth/forgot_password');
    }

    /** Hiện thông báo rồi chuyển trang tùy kết quả. */
    private function finish(array $result, $success_url, $error_url, $show_success = TRUE) {
        if (!$result['ok']) {
            $this->session->set_flashdata('error', $result['message']);
            redirect($error_url);
        }
        if ($show_success) {
            $this->session->set_flashdata('success', $result['message']);
        }
        redirect($success_url);
    }
}

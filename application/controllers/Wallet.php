<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Wallet Controller - Trang quản lý ví HCMUEPay
 * 
 * @property CI_Session     $session
 * @property CI_Input       $input
 * @property Wallet_model   $Wallet_model
 * @property Auth_model     $Auth_model
 * @property Message_model  $Message_model
 * @property Order_model    $Order_model
 */
class Wallet extends MY_Controller {

    protected $post_only = ['deposit', 'withdraw'];

    public function __construct() {
        parent::__construct();
        $this->load->model(['Wallet_model', 'Auth_model', 'Message_model', 'Order_model']);
        $this->load->library('session');
        $this->load->helper(['url', 'form']);
    }

    private function require_login() {
        if (!$this->session->userdata('logged_in')) {
            $this->session->set_flashdata('error', 'Bạn cần đăng nhập để thực hiện thao tác này.');
            redirect('auth');
            exit;
        }
    }

    // =========================================================
    // TRANG CHÍNH VÍ HCMUEPAY
    // =========================================================
    public function index() {
        $this->require_login();
        $user_id = $this->session->userdata('user_id');

        $data['wallet']       = $this->Wallet_model->get_or_create_wallet($user_id);
        $data['transactions'] = $this->Wallet_model->get_transactions($user_id, 15);
        $data['withdrawals']  = $this->Wallet_model->get_withdraw_requests($user_id);
        $data['user']         = $this->Auth_model->get_user_by_id($user_id);
        $data['unread_count'] = $this->Message_model->count_unread($user_id);
        $data['pending_count'] = $this->Order_model->count_action_required($user_id);

        $this->load->view('partials/header', $data);
        $this->load->view('wallet/index', $data);
        $this->load->view('partials/footer');
    }

    // =========================================================
    // NẠP TIỀN (PayOS Live Mode & Mock Mode)
    // =========================================================
    public function deposit() {
        $this->require_login();
        $user_id = $this->session->userdata('user_id');
        $amount  = (int)$this->input->post('amount'); // VNĐ không có số lẻ

        if ($amount < 1000) {
            $this->session->set_flashdata('error', 'Số tiền nạp tối thiểu là 1.000đ!');
            redirect('wallet');
            return;
        }

        if ($amount > 10000000) {
            $this->session->set_flashdata('error', 'Số tiền nạp tối đa là 10.000.000đ!');
            redirect('wallet');
            return;
        }

        // ============================================
        // KIỂM TRA CHẾ ĐỘ PAYOS
        // ============================================
        $payos_mode = $this->_get_payos_mode();

        if ($payos_mode === 'live') {
            $keys = $this->_get_payos_keys();
            if (empty($keys['client_id']) || empty($keys['api_key']) || empty($keys['checksum_key'])) {
                $this->session->set_flashdata('error', 'Cấu hình PayOS trong file .env chưa đầy đủ!');
                redirect('wallet');
                return;
            }

            // Ghi lại lệnh nạp TRƯỚC khi chuyển sang PayOS: mã nào, của ai, bao nhiêu tiền.
            // Khi quay về, chỉ lệnh này của đúng người này mới được cộng tiền.
            $order_code = $this->Wallet_model->create_deposit_order($user_id, $amount);

            // Chuẩn bị tham số ký (sắp xếp tăng dần theo bảng chữ cái A-Z)
            $params = [
                'amount'      => $amount,
                'cancelUrl'   => base_url('wallet/payos_cancel?orderCode=' . $order_code),
                'description' => 'NapTienHCMUEPay', // Chỉ ký chữ và số không dấu không dấu cách để tránh lỗi ký
                'orderCode'   => $order_code,
                'returnUrl'   => base_url('wallet/payos_callback?orderCode=' . $order_code)
            ];
            $params['signature'] = $this->_generate_payos_signature($params, $keys['checksum_key']);

            // Gọi API PayOS để tạo liên kết thanh toán (checkoutUrl)
            $res = http_json('POST', 'https://api-merchant.payos.vn/v2/payment-requests', $this->_payos_headers($keys), $params);
            if ($res['error'] !== '') {
                log_message('error', 'PayOS cURL Error: ' . $res['error']);
                $this->session->set_flashdata('error', 'Không kết nối được cổng thanh toán PayOS. Vui lòng thử lại sau.');
                redirect('wallet');
                return;
            }

            $res_data = $res['data'];
            if (isset($res_data['code'], $res_data['data']['checkoutUrl']) && $res_data['code'] === '00') {
                // Chuyển hướng người dùng đến trang thanh toán của PayOS
                redirect($res_data['data']['checkoutUrl']);
                return;
            }
            log_message('error', 'PayOS API Error: ' . (isset($res_data['desc']) ? $res_data['desc'] : 'HTTP ' . $res['status']));
            $this->session->set_flashdata('error', 'PayOS chưa tạo được liên kết thanh toán. Vui lòng thử lại sau.');
            redirect('wallet');
            return;
        }

        if ($payos_mode !== 'mock') {
            $this->session->set_flashdata('error', 'Chức năng nạp tiền chưa được cấu hình. Vui lòng liên hệ Admin.');
            redirect('wallet');
            return;
        }

        // CHẾ ĐỘ MOCK: Nạp tiền trực tiếp vào ví (chỉ khi .env ghi rõ WALLET_DEMO_MODE="true")
        $result = $this->Wallet_model->deposit(
            $user_id, 
            $amount, 
            '🎉 Nạp tiền HCMUEPay (+' . number_format($amount, 0, ',', '.') . 'đ)',
            'MOCK_' . time()
        );

        if ($result) {
            $this->session->set_flashdata('success', '✅ Nạp thành công ' . number_format($amount, 0, ',', '.') . 'đ vào ví HCMUEPay!');
        } else {
            $this->session->set_flashdata('error', '❌ Nạp tiền thất bại! Vui lòng thử lại.');
        }

        redirect('wallet');
    }

    // =========================================================
    // GỬI YÊU CẦU RÚT TIỀN
    // =========================================================
    public function withdraw() {
        $this->require_login();
        $user_id = $this->session->userdata('user_id');

        $amount         = (int)$this->input->post('amount');
        $bank_name      = $this->input->post('bank_name', TRUE);
        $account_number = $this->input->post('account_number', TRUE);
        $account_name   = $this->input->post('account_name', TRUE);

        if ($amount < 10000) {
            $this->session->set_flashdata('error', 'Số tiền rút tối thiểu là 10.000đ!');
            redirect('wallet');
            return;
        }

        if (empty($bank_name) || empty($account_number) || empty($account_name)) {
            $this->session->set_flashdata('error', 'Vui lòng điền đầy đủ thông tin ngân hàng!');
            redirect('wallet');
            return;
        }

        if (!preg_match('/^[0-9]{6,20}$/', $account_number)) {
            $this->session->set_flashdata('error', 'Số tài khoản chỉ gồm 6-20 chữ số!');
            redirect('wallet');
            return;
        }

        $result = $this->Wallet_model->create_withdraw_request($user_id, [
            'amount'         => $amount,
            'bank_name'      => $bank_name,
            'account_number' => $account_number,
            'account_name'   => $account_name,
        ]);

        if ($result === TRUE) {
            $this->session->set_flashdata('success', '✅ Đã gửi yêu cầu rút ' . number_format($amount, 0, ',', '.') . 'đ! Admin sẽ duyệt trong 24h.');
        } else {
            $this->session->set_flashdata('error', $result);
        }

        redirect('wallet');
    }

    // =========================================================
    // HELPER: Kiểm tra chế độ PayOS
    // =========================================================
    private function _get_payos_mode() {
        if (env_value('PAYOS_CLIENT_ID') !== '') {
            return 'live';
        }
        // Trước đây quên cấu hình PayOS là web tự chuyển sang "nạp tiền miễn phí", trong khi rút tiền
        // vẫn là tiền thật. Giờ phải bật chế độ demo một cách rõ ràng.
        return env_value('WALLET_DEMO_MODE') === 'true' ? 'mock' : 'off';
    }

    // =========================================================
    // HELPER: Lấy danh sách API Keys của PayOS từ file .env
    // =========================================================
    private function _get_payos_keys() {
        return [
            'client_id'    => env_value('PAYOS_CLIENT_ID'),
            'api_key'      => env_value('PAYOS_API_KEY'),
            'checksum_key' => env_value('PAYOS_CHECKSUM_KEY'),
        ];
    }

    private function _payos_headers(array $keys) {
        return ['x-client-id: ' . $keys['client_id'], 'x-api-key: ' . $keys['api_key']];
    }

    // =========================================================
    // HELPER: Tạo chữ ký (Signature) của PayOS bằng HMAC SHA256
    // =========================================================
    private function _generate_payos_signature($data, $checksum_key) {
        ksort($data);
        $query_parts = [];
        foreach ($data as $k => $v) {
            $query_parts[] = "$k=$v";
        }
        $query_str = implode('&', $query_parts);
        return hash_hmac('sha256', $query_str, $checksum_key);
    }

    // =========================================================
    // CALLBACK: Xử lý khi thanh toán PayOS thành công (returnUrl)
    // =========================================================
    public function payos_callback() {
        $this->require_login();
        $user_id = $this->session->userdata('user_id');
        $order_code = $this->input->get('orderCode');

        // Chỉ nhận đúng dãy số. Nếu nhận chuỗi tùy ý thì "123" và "123?x=1" là hai mã khác nhau trong
        // database nhưng cùng một giao dịch bên PayOS, và một lần trả tiền được cộng nhiều lần.
        $deposit = (is_string($order_code) && ctype_digit($order_code) && strlen($order_code) <= 16)
                 ? $this->Wallet_model->get_deposit_order($order_code, $user_id)
                 : NULL;
        if (!$deposit) {
            $this->session->set_flashdata('error', 'Mã nạp tiền không hợp lệ hoặc không phải của bạn!');
            redirect('wallet');
            return;
        }
        if ($deposit['status'] === 'completed') {
            $this->session->set_flashdata('success', 'Giao dịch nạp tiền này đã được cộng vào ví trước đó.');
            redirect('wallet');
            return;
        }

        // Gọi trực tiếp API lên PayOS để lấy thông tin chuẩn từ Server-to-Server
        $keys = $this->_get_payos_keys();
        $res  = http_json('GET', 'https://api-merchant.payos.vn/v2/payment-requests/' . $deposit['order_code'], $this->_payos_headers($keys));
        if (!$res['ok']) {
            log_message('error', 'PayOS Verify Transaction Error: ' . ($res['error'] ?: 'HTTP ' . $res['status']));
            $this->session->set_flashdata('error', 'Không thể kết nối đến PayOS để xác thực giao dịch! Hãy tải lại trang này sau ít phút.');
            redirect('wallet');
            return;
        }

        $tx = isset($res['data']['code'], $res['data']['data']) && $res['data']['code'] === '00' ? $res['data']['data'] : [];
        $paid = isset($tx['status'], $tx['orderCode'], $tx['amount'])
             && $tx['status'] === 'PAID'
             && (string) $tx['orderCode'] === (string) $deposit['order_code']
             && (int) $tx['amount'] === (int) $deposit['amount'];

        if (!$paid) {
            $this->session->set_flashdata('error', 'Giao dịch PayOS chưa được thanh toán.');
        } elseif ($this->Wallet_model->complete_deposit_order($deposit)) {
            $this->session->set_flashdata('success', '✅ Nạp thành công ' . number_format($deposit['amount'], 0, ',', '.') . 'đ qua cổng PayOS!');
        } else {
            $this->session->set_flashdata('error', 'Giao dịch này đã được xử lý.');
        }

        redirect('wallet');
    }

    // =========================================================
    // CANCEL: Xử lý khi hủy thanh toán PayOS (cancelUrl)
    // =========================================================
    public function payos_cancel() {
        $this->session->set_flashdata('error', 'Bạn đã hủy yêu cầu nạp tiền qua cổng PayOS.');
        redirect('wallet');
    }
}

<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Wallet_model - Quản lý ví điện tử HCMUEPay
 * 
 * @property CI_DB_query_builder $db
 */
class Wallet_model extends CI_Model {

    public function __construct() {
        parent::__construct();
        $this->load->database();
    }

    /**
     * Lấy hoặc tạo ví cho user
     * Mỗi user có duy nhất 1 ví, tự động tạo nếu chưa có
     */
    public function get_or_create_wallet($user_id) {
        $wallet = $this->db->where('user_id', $user_id)->get('hcmuepay_wallets')->row_array();
        
        if (!$wallet) {
            $this->db->insert('hcmuepay_wallets', ['user_id' => $user_id]);
            $wallet = $this->db->where('user_id', $user_id)->get('hcmuepay_wallets')->row_array();
        }
        
        return $wallet;
    }

    /**
     * Lấy ví theo wallet_id
     */
    public function get_wallet_by_id($id) {
        return $this->db->where('id', $id)->get('hcmuepay_wallets')->row_array();
    }

    // =========================================================
    // NẠP TIỀN VÀO VÍ (Deposit — PayOS Webhook hoặc Mock)
    // =========================================================

    /**
     * Nạp tiền vào ví — cộng số dư khả dụng
     * @param int    $user_id    Chủ ví
     * @param float  $amount     Số tiền nạp
     * @param string $desc       Nội dung giao dịch
     * @param string $payos_ref  Mã tham chiếu PayOS (nullable)
     * @return bool
     */
    public function deposit($user_id, $amount, $desc = '', $payos_ref = null) {
        $wallet = $this->get_or_create_wallet($user_id);
        
        $this->db->trans_start();
        
        // Cộng số dư
        $this->db->set('balance', 'balance + ' . (float)$amount, FALSE);
        $this->db->where('id', $wallet['id']);
        $this->db->update('hcmuepay_wallets');
        
        // Ghi lịch sử
        $this->db->insert('hcmuepay_transactions', [
            'wallet_id'       => $wallet['id'],
            'amount'          => $amount,
            'type'            => 'deposit',
            'status'          => 'completed',
            'description'     => $desc ?: 'Nạp tiền vào ví HCMUEPay',
            'payos_reference' => $payos_ref,
        ]);
        
        $this->db->trans_complete();
        return $this->db->trans_status();
    }

    /**
     * Ghi lại một lệnh nạp PayOS trước khi chuyển người dùng sang trang thanh toán.
     * @return int  orderCode duy nhất
     */
    public function create_deposit_order($user_id, $amount) {
        $order_code = time() * 1000 + random_int(0, 999);
        $this->db->insert('hcmuepay_deposits', [
            'user_id' => $user_id, 'order_code' => $order_code, 'amount' => $amount,
        ]);
        return $order_code;
    }

    /** Lệnh nạp phải tồn tại VÀ thuộc về đúng người đang đăng nhập. */
    public function get_deposit_order($order_code, $user_id) {
        return $this->db->get_where('hcmuepay_deposits', [
            'order_code' => $order_code, 'user_id' => (int) $user_id,
        ])->row_array();
    }

    /**
     * Cộng tiền cho một lệnh nạp PayOS, đúng một lần duy nhất.
     * Câu UPDATE có điều kiện status = 'pending' nên hai request chạy cùng lúc thì chỉ một cái thắng.
     */
    public function complete_deposit_order(array $deposit) {
        $this->db->trans_begin();
        $this->db->where('id', $deposit['id'])->where('status', 'pending')
                 ->update('hcmuepay_deposits', ['status' => 'completed', 'completed_at' => date('Y-m-d H:i:s')]);

        $ok = $this->db->affected_rows() === 1
           && $this->deposit($deposit['user_id'], $deposit['amount'],
                             'Nạp tiền tự động qua PayOS (Mã: ' . $deposit['order_code'] . ')', $deposit['order_code']);
        return $this->finish_transaction($ok);
    }

    private function finish_transaction($ok) {
        if (!$ok || $this->db->trans_status() === FALSE) {
            $this->db->trans_rollback();
            return FALSE;
        }
        return $this->db->trans_commit();
    }

    // =========================================================
    // TIỀN TẠM GIỮ (ESCROW)
    //
    // Khi người mua trả tiền, dòng giao dịch type='receive', status='pending' của người bán chính là
    // "biên lai tạm giữ". Giải ngân hay hoàn tiền đều đọc SỐ TIỀN TỪ BIÊN LAI NÀY, không tính lại từ
    // giá bài đăng (người bán sửa được giá). Biên lai chỉ dùng được một lần.
    //
    // Ba hàm dưới phải được gọi bên trong transaction của Order_model, sau khi đã khóa dòng đơn hàng.
    // =========================================================

    /**
     * Trừ ví người mua, đưa vào số dư tạm giữ của người bán.
     * @return bool|string  TRUE nếu thành công, chuỗi báo lỗi nếu thất bại
     */
    public function hold_payment($buyer_id, $seller_id, $order_id, $amount) {
        $amount = (float) $amount;
        if ($amount < 0) {
            return 'Số tiền không hợp lệ!';
        }
        $this->get_or_create_wallet($buyer_id);
        $this->get_or_create_wallet($seller_id);

        // Khóa cả hai ví theo cùng một thứ tự (id tăng dần) để hai đơn chéo nhau không khóa chết lẫn nhau
        $wallets = [];
        $rows = $this->db->query(
            'SELECT * FROM hcmuepay_wallets WHERE user_id IN (?, ?) ORDER BY id FOR UPDATE',
            [(int) $buyer_id, (int) $seller_id]
        )->result_array();
        foreach ($rows as $row) {
            $wallets[(int) $row['user_id']] = $row;
        }
        $buyer_wallet  = $wallets[(int) $buyer_id];
        $seller_wallet = $wallets[(int) $seller_id];

        if ((float) $buyer_wallet['balance'] < $amount) {
            return 'Số dư ví không đủ! Bạn cần nạp thêm ' . number_format($amount - $buyer_wallet['balance'], 0, ',', '.') . 'đ.';
        }

        $this->change_wallet($buyer_wallet['id'], -$amount, 0);
        $this->change_wallet($seller_wallet['id'], 0, $amount);

        $this->db->insert('hcmuepay_transactions', [
            'wallet_id'   => $buyer_wallet['id'],
            'order_id'    => $order_id,
            'amount'      => -$amount,
            'type'        => 'payment',
            'status'      => 'completed',
            'description' => 'Thanh toán đơn hàng #' . $order_id,
        ]);
        $this->db->insert('hcmuepay_transactions', [
            'wallet_id'   => $seller_wallet['id'],
            'order_id'    => $order_id,
            'amount'      => $amount,
            'type'        => 'receive',
            'status'      => 'pending', // biên lai tạm giữ
            'description' => 'Tạm giữ tiền đơn hàng #' . $order_id . ' (Chờ giao sách)',
        ]);
        return TRUE;
    }

    /** Giao sách xong: chuyển tiền tạm giữ thành số dư khả dụng của người bán. */
    public function release_escrow($order_id) {
        $receipt = $this->take_receipt($order_id, 'completed', 'Nhận tiền đơn hàng #' . $order_id . ' (Đã giao sách thành công)');
        if (!$receipt) {
            return FALSE;
        }
        $this->change_wallet($receipt['wallet_id'], (float) $receipt['amount'], -(float) $receipt['amount']);
        return TRUE;
    }

    /** Đơn bị hủy: trả tiền tạm giữ về ví người mua. */
    public function refund_order($buyer_id, $order_id) {
        $receipt = $this->take_receipt($order_id, 'failed', 'Đơn hàng #' . $order_id . ' đã hủy, tiền tạm giữ trả lại người mua');
        if (!$receipt) {
            return FALSE;
        }
        $amount       = (float) $receipt['amount'];
        $buyer_wallet = $this->get_or_create_wallet($buyer_id);
        $this->change_wallet($receipt['wallet_id'], 0, -$amount);
        $this->change_wallet($buyer_wallet['id'], $amount, 0);

        $this->db->insert('hcmuepay_transactions', [
            'wallet_id'   => $buyer_wallet['id'],
            'order_id'    => $order_id,
            'amount'      => $amount,
            'type'        => 'refund',
            'status'      => 'completed',
            'description' => 'Hoàn tiền đơn hàng #' . $order_id,
        ]);
        return TRUE;
    }

    /** Lấy biên lai tạm giữ của đơn và đánh dấu đã dùng. Trả về NULL nếu không còn biên lai. */
    private function take_receipt($order_id, $new_status, $description) {
        $receipt = $this->db->query(
            "SELECT * FROM hcmuepay_transactions
             WHERE order_id = ? AND type = 'receive' AND status = 'pending'
             ORDER BY id LIMIT 1 FOR UPDATE",
            [(int) $order_id]
        )->row_array();
        if (!$receipt) {
            log_message('error', 'Wallet: đơn #' . (int) $order_id . ' không còn tiền tạm giữ để xử lý.');
            return NULL;
        }
        $this->db->where('id', $receipt['id'])
                 ->update('hcmuepay_transactions', ['status' => $new_status, 'description' => $description]);
        return $receipt;
    }

    private function change_wallet($wallet_id, $balance_delta, $holding_delta) {
        return $this->db->query(
            'UPDATE hcmuepay_wallets SET balance = balance + ?, holding_balance = holding_balance + ? WHERE id = ?',
            [(float) $balance_delta, (float) $holding_delta, (int) $wallet_id]
        );
    }

    /** Số tiền người mua đã thật sự trả bằng ví cho đơn này (dùng khi đảo ngược phán quyết). */
    public function get_paid_amount($order_id) {
        $row = $this->db->select('amount')->where('order_id', (int) $order_id)->where('type', 'payment')
                        ->order_by('id', 'ASC')->limit(1)->get('hcmuepay_transactions')->row_array();
        return $row ? abs((float) $row['amount']) : 0.0;
    }

    // =========================================================
    // LỊCH SỬ GIAO DỊCH
    // =========================================================

    /**
     * Lấy lịch sử giao dịch của user (phân trang)
     */
    public function get_transactions($user_id, $limit = 20, $offset = 0) {
        $wallet = $this->get_or_create_wallet($user_id);
        
        return $this->db->where('wallet_id', $wallet['id'])
                        ->order_by('created_at', 'DESC')
                        ->limit($limit, $offset)
                        ->get('hcmuepay_transactions')
                        ->result_array();
    }

    /**
     * Đếm tổng số giao dịch
     */
    public function count_transactions($user_id) {
        $wallet = $this->get_or_create_wallet($user_id);
        return $this->db->where('wallet_id', $wallet['id'])->count_all_results('hcmuepay_transactions');
    }

    // =========================================================
    // YÊU CẦU RÚT TIỀN
    // =========================================================

    /**
     * Tạo yêu cầu rút tiền
     */
    public function create_withdraw_request($user_id, $data) {
        $wallet = $this->get_or_create_wallet($user_id);
        $amount = (float)$data['amount'];

        $this->db->trans_start();

        // Kiểm tra và trừ số dư trong CÙNG một câu lệnh. Nếu kiểm tra trước rồi mới trừ, gửi hai yêu cầu
        // cùng lúc thì cả hai đều thấy "đủ tiền" và rút được gấp đôi.
        $this->db->query('UPDATE hcmuepay_wallets SET balance = balance - ? WHERE id = ? AND balance >= ?',
                         [$amount, (int) $wallet['id'], $amount]);
        if ($this->db->affected_rows() !== 1) {
            $this->db->trans_rollback();
            return 'Số dư không đủ để rút!';
        }
        
        // Tạo yêu cầu
        $this->db->insert('hcmuepay_withdraw_requests', [
            'user_id'        => $user_id,
            'amount'         => $amount,
            'bank_name'      => $data['bank_name'],
            'account_number' => $data['account_number'],
            'account_name'   => $data['account_name'],
        ]);
        
        // Ghi lịch sử
        $this->db->insert('hcmuepay_transactions', [
            'wallet_id'   => $wallet['id'],
            'amount'      => -$amount,
            'type'        => 'withdraw',
            'status'      => 'pending',
            'description' => 'Yêu cầu rút ' . number_format($amount, 0, ',', '.') . 'đ về ' . $data['bank_name'],
        ]);
        
        $this->db->trans_complete();
        return $this->db->trans_status() ? TRUE : 'Lỗi hệ thống!';
    }

    /**
     * Lấy danh sách yêu cầu rút tiền của user
     */
    public function get_withdraw_requests($user_id) {
        return $this->db->where('user_id', $user_id)
                        ->order_by('created_at', 'DESC')
                        ->get('hcmuepay_withdraw_requests')
                        ->result_array();
    }

    /**
     * Admin: Lấy tất cả yêu cầu rút tiền (pending)
     */
    public function get_all_pending_withdrawals() {
        $this->db->select('hcmuepay_withdraw_requests.*, users.full_name, users.email');
        $this->db->from('hcmuepay_withdraw_requests');
        $this->db->join('users', 'users.id = hcmuepay_withdraw_requests.user_id', 'left');
        $this->db->where('hcmuepay_withdraw_requests.status', 'pending');
        $this->db->order_by('hcmuepay_withdraw_requests.created_at', 'ASC');
        return $this->db->get()->result_array();
    }

    /**
     * Admin: Lấy lịch sử yêu cầu rút tiền đã xử lý (approved, rejected)
     */
    public function get_all_processed_withdrawals($limit = 50) {
        $this->db->select('hcmuepay_withdraw_requests.*, users.full_name, users.email');
        $this->db->from('hcmuepay_withdraw_requests');
        $this->db->join('users', 'users.id = hcmuepay_withdraw_requests.user_id', 'left');
        $this->db->where('hcmuepay_withdraw_requests.status !=', 'pending');
        $this->db->order_by('hcmuepay_withdraw_requests.processed_at', 'DESC');
        $this->db->limit($limit);
        return $this->db->get()->result_array();
    }

    /**
     * Admin: Duyệt yêu cầu rút tiền. Chỉ yêu cầu còn 'pending' mới duyệt được,
     * nếu không thì một yêu cầu đã từ chối (đã hoàn tiền) vẫn có thể bị duyệt chi thêm lần nữa.
     */
    public function approve_withdrawal($id) {
        $this->db->where('id', $id)->where('status', 'pending');
        $this->db->update('hcmuepay_withdraw_requests', [
            'status'       => 'approved',
            'processed_at' => date('Y-m-d H:i:s'),
        ]);
        return $this->db->affected_rows() === 1;
    }

    /**
     * Admin: Từ chối yêu cầu rút tiền (hoàn lại balance)
     */
    public function reject_withdrawal($id, $note = '') {
        $this->db->trans_begin();
        $this->db->where('id', $id)->where('status', 'pending');
        $this->db->update('hcmuepay_withdraw_requests', [
            'status'       => 'rejected',
            'admin_note'   => $note,
            'processed_at' => date('Y-m-d H:i:s'),
        ]);
        $ok = $this->db->affected_rows() === 1;
        if ($ok) {
            $req    = $this->db->where('id', $id)->get('hcmuepay_withdraw_requests')->row_array();
            $wallet = $this->get_or_create_wallet($req['user_id']);
            $ok     = $this->change_wallet($wallet['id'], (float) $req['amount'], 0);
        }
        return $this->finish_transaction($ok);
    }

    /**
     * Đếm yêu cầu rút tiền đang chờ (badge cho Admin)
     */
    public function count_pending_withdrawals() {
        return $this->db->where('status', 'pending')->count_all_results('hcmuepay_withdraw_requests');
    }

    /**
     * Admin đảo ngược phán quyết tranh chấp: Thu hồi tiền bên này hoàn/bồi thường cho bên kia
     * @param int    $buyer_id
     * @param int    $seller_id
     * @param int    $order_id
     * @param float  $amount
     * @param string $reverse_to  'buyer' (Bồi thường Buyer, thu hồi Seller) hoặc 'seller' (Giải ngân Seller, thu hồi Buyer)
     * @return bool
     */
    public function reverse_dispute_wallets($buyer_id, $seller_id, $order_id, $amount, $reverse_to) {
        $buyer_wallet  = $this->get_or_create_wallet($buyer_id);
        $seller_wallet = $this->get_or_create_wallet($seller_id);

        $this->db->trans_start();

        if ($reverse_to === 'buyer') {
            // 1. Thu hồi từ Seller (Cho phép âm tài khoản)
            $this->db->set('balance', 'balance - ' . (float)$amount, FALSE);
            $this->db->where('id', $seller_wallet['id']);
            $this->db->update('hcmuepay_wallets');

            // 2. Bồi thường / Hoàn tiền cho Buyer
            $this->db->set('balance', 'balance + ' . (float)$amount, FALSE);
            $this->db->where('id', $buyer_wallet['id']);
            $this->db->update('hcmuepay_wallets');

            // 3. Ghi lịch sử giao dịch thu hồi (Seller)
            $this->db->insert('hcmuepay_transactions', [
                'wallet_id'   => $seller_wallet['id'],
                'order_id'    => $order_id,
                'amount'      => -$amount,
                'type'        => 'withdraw',
                'status'      => 'completed',
                'description' => 'Thu hồi tiền đơn #' . $order_id . ' do Admin đảo ngược phân xử khiếu nại',
            ]);

            // 4. Ghi lịch sử giao dịch bồi hoàn (Buyer)
            $this->db->insert('hcmuepay_transactions', [
                'wallet_id'   => $buyer_wallet['id'],
                'order_id'    => $order_id,
                'amount'      => $amount,
                'type'        => 'refund',
                'status'      => 'completed',
                'description' => 'Nhận tiền bồi hoàn đơn #' . $order_id . ' do Admin đảo ngược phân xử',
            ]);

        } else if ($reverse_to === 'seller') {
            // 1. Thu hồi từ Buyer (Cho phép âm tài khoản)
            $this->db->set('balance', 'balance - ' . (float)$amount, FALSE);
            $this->db->where('id', $buyer_wallet['id']);
            $this->db->update('hcmuepay_wallets');

            // 2. Giải ngân cho Seller
            $this->db->set('balance', 'balance + ' . (float)$amount, FALSE);
            $this->db->where('id', $seller_wallet['id']);
            $this->db->update('hcmuepay_wallets');

            // 3. Ghi lịch sử giao dịch thu hồi (Buyer)
            $this->db->insert('hcmuepay_transactions', [
                'wallet_id'   => $buyer_wallet['id'],
                'order_id'    => $order_id,
                'amount'      => -$amount,
                'type'        => 'withdraw',
                'status'      => 'completed',
                'description' => 'Thu hồi tiền đơn #' . $order_id . ' do Admin đảo ngược phán quyết tranh chấp',
            ]);

            // 4. Ghi lịch sử giao dịch giải ngân (Seller)
            $this->db->insert('hcmuepay_transactions', [
                'wallet_id'   => $seller_wallet['id'],
                'order_id'    => $order_id,
                'amount'      => $amount,
                'type'        => 'receive',
                'status'      => 'completed',
                'description' => 'Nhận tiền giải ngân đơn #' . $order_id . ' do Admin đảo ngược phán quyết',
            ]);
        }

        $this->db->trans_complete();
        return $this->db->trans_status();
    }
}

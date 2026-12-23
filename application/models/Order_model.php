<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class Order_model extends CI_Model {

    public function __construct() {
        parent::__construct();
        $this->load->database();
        
        // Tự động kiểm tra và thêm cột otp_created_at vào bảng orders nếu chưa tồn tại
        try {
            if (!$this->db->field_exists('otp_created_at', 'orders')) {
                $this->load->dbforge();
                $fields = [
                    'otp_created_at' => [
                        'type' => 'TIMESTAMP',
                        'null' => TRUE,
                        'default' => NULL
                    ]
                ];
                $this->dbforge->add_column('orders', $fields);
            }
        } catch (\Throwable $e) {
            log_message('error', 'Order_model: không thể thêm cột otp_created_at: ' . $e->getMessage());
        }
    }

    // Giá đã chốt của đơn; đơn tạo trước khi có cột unit_price thì dùng tạm giá bài đăng
    const AGREED_PRICE = 'COALESCE(orders.unit_price, posts.price) AS price';
    // Các trạng thái mà sách đã bị trừ khỏi kho
    const STOCK_TAKEN = ['confirmed', 'processing', 'delivering', 'disputed'];
    // Các trạng thái đơn còn đang chạy, chưa được xóa bài hay xóa tài khoản liên quan
    const OPEN = ['pending', 'confirmed', 'processing', 'delivering', 'disputed'];

    // Tạo đơn hàng mới (người mua gửi yêu cầu). $data phải có 'unit_price': giá được chốt ngay lúc này,
    // về sau người bán sửa giá bài đăng cũng không ảnh hưởng đơn đã đặt.
    public function create_order($data) {
        $this->db->insert('orders', $data);
        return $this->db->insert_id();
    }

    // =========================================================
    // ĐỔI TRẠNG THÁI ĐƠN (kèm kho sách và tiền)
    //
    // Mỗi hàm dưới là một transaction: khóa dòng đơn hàng (FOR UPDATE), kiểm tra lại trạng thái, rồi mới
    // đổi trạng thái + kho + tiền cùng lúc. Bấm hai lần hoặc gửi hai request song song thì request sau
    // phải chờ, và khi tới lượt nó thấy trạng thái đã đổi nên bị từ chối. Trả về TRUE hoặc câu báo lỗi.
    // =========================================================

    /** Người bán xác nhận: pending -> confirmed và trừ kho. */
    public function confirm_order($id, $seller_id) {
        return $this->change_order($id, ['pending'], function ($order) use ($seller_id) {
            if ((int) $order['seller_id'] !== (int) $seller_id) {
                return 'Không thể xác nhận đơn hàng này!';
            }
            if (!$this->Trade_model->decrement_quantity($order['post_id'], $order['quantity'])) {
                return '❌ Không đủ sách trong kho để xác nhận!';
            }
            return ['status' => 'confirmed'];
        });
    }

    /** Người mua chọn cách trả tiền: confirmed -> processing, trả bằng ví thì tạm giữ tiền. */
    public function checkout_order($id, $buyer_id, $method) {
        return $this->change_order($id, ['confirmed'], function ($order) use ($buyer_id, $method) {
            if ((int) $order['buyer_id'] !== (int) $buyer_id || $order['payment_status'] !== 'unpaid') {
                return 'Đơn hàng không hợp lệ để thanh toán.';
            }
            if ($method === 'wallet') {
                $this->load->model('Wallet_model');
                $paid = $this->Wallet_model->hold_payment(
                    $order['buyer_id'], $order['seller_id'], $order['id'], $order['price'] * $order['quantity']
                );
                if ($paid !== TRUE) {
                    return $paid;
                }
            }
            return self::new_handover_code() + [
                'status'         => 'processing',
                'payment_method' => $method,
                'payment_status' => $method === 'wallet' ? 'paid' : 'unpaid',
                'unit_price'     => $order['price'],
            ];
        });
    }

    /** Hoàn tất đơn: tiền tạm giữ về ví người bán. */
    public function complete_order($id, array $from, array $extra = []) {
        return $this->change_order($id, $from, function ($order) use ($extra) {
            if ($order['payment_method'] === 'wallet' && $order['payment_status'] === 'paid') {
                $this->load->model('Wallet_model');
                if (!$this->Wallet_model->release_escrow($order['id'])) {
                    return 'Không tìm thấy khoản tiền tạm giữ của đơn này. Vui lòng liên hệ Admin.';
                }
            }
            return ['status' => 'completed', 'qr_token' => NULL, 'otp_code' => NULL] + $extra;
        });
    }

    /** Hủy hoặc từ chối đơn: trả sách về kho, trả tiền về ví người mua. */
    public function cancel_order($id, array $from, $to = 'cancelled', array $extra = []) {
        return $this->change_order($id, $from, function ($order) use ($to, $extra) {
            $update = ['status' => $to, 'qr_token' => NULL, 'otp_code' => NULL] + $extra;
            if (in_array($order['status'], self::STOCK_TAKEN, TRUE)) {
                $this->Trade_model->increment_quantity($order['post_id'], $order['quantity']);
            }
            if ($order['payment_method'] === 'wallet' && $order['payment_status'] === 'paid') {
                $this->load->model('Wallet_model');
                if (!$this->Wallet_model->refund_order($order['buyer_id'], $order['id'])) {
                    return 'Không tìm thấy khoản tiền tạm giữ của đơn này. Vui lòng liên hệ Admin.';
                }
                $update['payment_status'] = 'refunded';
            }
            return $update;
        });
    }

    /** Người mua khiếu nại: tiền tiếp tục được giữ, mã giao nhận cũ hết tác dụng. */
    public function dispute_order($id, $reason) {
        return $this->change_order($id, ['confirmed', 'processing', 'delivering'], function () use ($reason) {
            return ['status' => 'disputed', 'reject_reason' => $reason, 'qr_token' => NULL, 'otp_code' => NULL];
        });
    }

    /**
     * Khung chung: khóa đơn, kiểm tra trạng thái, chạy $decide, lưu kết quả.
     * $decide trả về mảng cột cần cập nhật, hoặc chuỗi báo lỗi để hủy toàn bộ.
     */
    public function change_order($id, array $from, callable $decide) {
        $this->load->model('Trade_model');
        $this->db->trans_begin();

        $this->db->query('SELECT id FROM orders WHERE id = ? FOR UPDATE', [(int) $id]);
        $order  = $this->get_order_by_id($id);
        $update = ($order && in_array($order['status'], $from, TRUE))
                ? $decide($order)
                : 'Đơn hàng này không còn ở trạng thái cho phép thao tác. Vui lòng tải lại trang.';

        if (is_array($update)) {
            $this->db->where('id', (int) $id)->update('orders', $update);
        }
        if (!is_array($update) || $this->db->trans_status() === FALSE) {
            $this->db->trans_rollback();
            return is_string($update) ? $update : 'Lỗi hệ thống, thao tác đã được hủy. Vui lòng thử lại.';
        }
        $this->db->trans_commit();
        return TRUE;
    }

    /** Mã giao nhận mới. random_int/random_bytes không đoán trước được, khác với rand() và uniqid(). */
    public static function new_handover_code() {
        return [
            'qr_token'       => bin2hex(random_bytes(32)),
            'otp_code'       => str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT),
            'otp_created_at' => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * Mã QR/OTP là bằng chứng người mua ĐÃ NHẬN SÁCH, nên chỉ người mua được thấy.
     * Phải gọi hàm này trước khi đưa đơn hàng ra view hoặc API.
     */
    public static function hide_handover_code(array $order, $viewer_id) {
        if ((int) $order['buyer_id'] !== (int) $viewer_id) {
            unset($order['qr_token'], $order['otp_code'], $order['otp_created_at']);
        }
        return $order;
    }

    // Còn đơn đang chạy liên quan đến user này (mua hoặc bán)?
    public function user_has_open_orders($user_id) {
        return $this->db->group_start()->where('buyer_id', $user_id)->or_where('seller_id', $user_id)->group_end()
                        ->where_in('status', self::OPEN)->count_all_results('orders') > 0;
    }

    // Lấy đơn theo ID (kèm thông tin đầy đủ)
    public function get_order_by_id($id) {
        $this->db->select('orders.*, 
            posts.title as post_title, posts.image_url, posts.quantity as post_quantity,
            seller.full_name as seller_name, seller.username as seller_username, seller.avatar as seller_avatar,
            buyer.full_name  as buyer_name,  buyer.username  as buyer_username, buyer.avatar as buyer_avatar');
        $this->db->select('IF(seller.phone_visible = 1, seller.phone, NULL) AS seller_phone', FALSE);
        $this->db->select(self::AGREED_PRICE, FALSE);
        $this->db->from('orders');
        $this->db->join('posts',       'posts.id    = orders.post_id',    'left');
        $this->db->join('users seller','seller.id   = orders.seller_id',  'left');
        $this->db->join('users buyer', 'buyer.id    = orders.buyer_id',   'left');
        $this->db->where('orders.id', $id);
        return $this->db->get()->row_array();
    }

    // Lấy đơn mua của 1 user (tab Mua)
    public function get_orders_as_buyer($buyer_id) {
        $this->db->select('orders.*, 
            posts.title as post_title, posts.image_url,
            seller.full_name as seller_name, seller.username as seller_username, seller.avatar as seller_avatar');
        $this->db->select(self::AGREED_PRICE, FALSE);
        $this->db->from('orders');
        $this->db->join('posts',       'posts.id  = orders.post_id',   'left');
        $this->db->join('users seller','seller.id = orders.seller_id', 'left');
        $this->db->where('orders.buyer_id', $buyer_id);
        $this->db->order_by('orders.created_at', 'DESC');
        return $this->db->get()->result_array();
    }

    // Lấy đơn bán của 1 user (tab Bán)
    public function get_orders_as_seller($seller_id) {
        $this->db->select('orders.*, 
            posts.title as post_title, posts.image_url,
            buyer.full_name  as buyer_name,  buyer.username as buyer_username, buyer.avatar as buyer_avatar');
        $this->db->select(self::AGREED_PRICE, FALSE);
        $this->db->from('orders');
        $this->db->join('posts',       'posts.id = orders.post_id',   'left');
        $this->db->join('users buyer', 'buyer.id = orders.buyer_id',  'left');
        $this->db->where('orders.seller_id', $seller_id);
        $this->db->order_by('orders.created_at', 'DESC');
        return $this->db->get()->result_array();
    }

    // Kiểm tra người mua đã có đơn pending/confirmed với bài này chưa
    public function has_active_order($post_id, $buyer_id) {
        $this->db->where('post_id', $post_id);
        $this->db->where('buyer_id', $buyer_id);
        $this->db->where_in('status', ['pending', 'confirmed']);
        return $this->db->get('orders')->num_rows() > 0;
    }

    // Kiểm tra đơn đã completed (để mở khóa đánh giá)
    public function has_completed_order($post_id, $buyer_id) {
        $this->db->where('post_id',  $post_id);
        $this->db->where('buyer_id', $buyer_id);
        $this->db->where('status',   'completed');
        return $this->db->get('orders')->row_array();
    }

    // Đếm đơn pending cho seller (thông báo)
    public function count_pending_for_seller($seller_id) {
        return $this->db->where('seller_id', $seller_id)
                        ->where('status', 'pending')
                        ->count_all_results('orders');
    }

    // Đếm số lượng đơn hàng cần người dùng xử lý (Action Required)
    public function count_action_required($user_id) {
        // Đơn chờ người bán xác nhận
        $seller_action = $this->db->where('seller_id', $user_id)
                                  ->where('status', 'pending')
                                  ->count_all_results('orders');
        
        // Đơn chờ người mua thanh toán (chọn phương thức)
        $buyer_action = $this->db->where('buyer_id', $user_id)
                                 ->group_start()
                                     ->where('status', 'confirmed')
                                     // Thêm các trạng thái khác của buyer nếu cần trong tương lai
                                 ->group_end()
                                 ->count_all_results('orders');
                                 
        return $seller_action + $buyer_action;
    }

    // Lấy đơn confirmed của người mua (để hiện nút "Đã nhận")
    public function get_confirmed_order($post_id, $buyer_id) {
        $this->db->where('post_id',  $post_id);
        $this->db->where('buyer_id', $buyer_id);
        $this->db->where('status',   'confirmed');
        return $this->db->get('orders')->row_array();
    }

    // Lấy tổng số đơn hoàn thành của seller (cho thống kê)
    public function count_completed_as_seller($seller_id) {
        return $this->db->where('seller_id', $seller_id)
                        ->where('status', 'completed')
                        ->count_all_results('orders');
    }
    // [ADMIN] Lấy tất cả đơn hoàn thành (để kiểm duyệt thanh toán)
    public function get_completed_orders() {
        $this->db->select('orders.*, 
            posts.title as post_title, posts.image_url,
            seller.full_name as seller_name, seller.username as seller_username,
            buyer.full_name  as buyer_name,  buyer.username  as buyer_username');
        $this->db->select(self::AGREED_PRICE, FALSE);
        $this->db->from('orders');
        $this->db->join('posts',       'posts.id    = orders.post_id',   'left');
        $this->db->join('users seller','seller.id   = orders.seller_id', 'left');
        $this->db->join('users buyer', 'buyer.id    = orders.buyer_id',  'left');
        $this->db->where('orders.status', 'completed');
        $this->db->order_by('orders.updated_at', 'DESC');
        return $this->db->get()->result_array();
    }
    // Lấy các đơn hàng đang giao (delivering) trên 24h
    public function get_delivering_over_24h() {
        $this->db->select('orders.*, posts.title as post_title');
        $this->db->select(self::AGREED_PRICE, FALSE);
        $this->db->from('orders');
        $this->db->join('posts', 'posts.id = orders.post_id', 'left');
        $this->db->where('orders.status', 'delivering');
        $this->db->where('orders.updated_at <', date('Y-m-d H:i:s', strtotime('-24 hours')));
        return $this->db->get()->result_array();
    }

    // Lấy các đơn hàng đã hoàn thành (completed) trên 24h mà chưa có đánh giá
    public function get_completed_unrated_over_24h() {
        $this->db->select('orders.*');
        $this->db->from('orders');
        $this->db->where('orders.status', 'completed');
        $this->db->where('orders.updated_at <', date('Y-m-d H:i:s', strtotime('-24 hours')));
        // Lọc những đơn chưa có đánh giá
        $this->db->where('NOT EXISTS (SELECT 1 FROM ratings WHERE ratings.order_id = orders.id)', '', FALSE);
        return $this->db->get()->result_array();
    }

    // [ADMIN] Lấy tất cả đơn đang tranh chấp (để Admin phân xử)
    public function get_disputed_orders() {
        $this->db->select('orders.*, 
            posts.title as post_title, posts.image_url,
            seller.full_name as seller_name, seller.username as seller_username,
            buyer.full_name  as buyer_name,  buyer.username  as buyer_username');
        $this->db->select(self::AGREED_PRICE, FALSE);
        $this->db->from('orders');
        $this->db->join('posts',       'posts.id    = orders.post_id',   'left');
        $this->db->join('users seller','seller.id   = orders.seller_id', 'left');
        $this->db->join('users buyer', 'buyer.id    = orders.buyer_id',  'left');
        $this->db->where('orders.status', 'disputed');
        $this->db->order_by('orders.updated_at', 'ASC'); // Đơn cũ nhất hiển thị trước
        return $this->db->get()->result_array();
    }

    // [ADMIN] Lấy lịch sử tất cả đơn hàng đã được phân xử tranh chấp xong
    public function get_resolved_disputes() {
        $this->db->select('orders.*, 
            posts.title as post_title, posts.image_url,
            seller.full_name as seller_name, seller.username as seller_username,
            buyer.full_name  as buyer_name,  buyer.username  as buyer_username');
        $this->db->select(self::AGREED_PRICE, FALSE);
        $this->db->from('orders');
        $this->db->join('posts',       'posts.id    = orders.post_id',   'left');
        $this->db->join('users seller','seller.id   = orders.seller_id', 'left');
        $this->db->join('users buyer', 'buyer.id    = orders.buyer_id',  'left');
        $this->db->group_start();
        $this->db->where('orders.status', 'completed');
        $this->db->or_where('orders.status', 'cancelled');
        $this->db->group_end();
        $this->db->like('orders.reject_reason', '[ADMIN] Kết luận:');
        $this->db->order_by('orders.updated_at', 'DESC');
        return $this->db->get()->result_array();
    }
}

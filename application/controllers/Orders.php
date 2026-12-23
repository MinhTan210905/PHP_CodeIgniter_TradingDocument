<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * @property CI_Session $session
 * @property CI_Input $input
 * @property Order_model $Order_model
 * @property Trade_model $Trade_model
 * @property Rating_model $Rating_model
 * @property Message_model $Message_model
 * @property Realtime $realtime
 * @property Rate_limiter $rate_limiter
 */
class Orders extends MY_Controller {

    protected $post_only = [
        'request_buy', 'confirm', 'reject', 'process_checkout', 'dispute',
        'submit_rating', 'cancel', 'verify_handover', 'report_seller',
    ];

    public function __construct() {
        parent::__construct();
        $this->load->model(['Order_model', 'Trade_model', 'Rating_model', 'Message_model']);
        $this->load->library(['session', 'realtime', 'rate_limiter']);
        $this->load->helper(['url', 'form']);
    }

    // [AJAX] API lấy số đơn hàng cần xử lý
    public function ajax_get_action_required_count() {
        if (!$this->session->userdata('logged_in')) {
            echo json_encode(['success' => false, 'error' => 'Not logged in']);
            return;
        }
        $user_id = $this->session->userdata('user_id');
        $this->load->model('Order_model');
        $count = $this->Order_model->count_action_required($user_id);
        echo json_encode(['success' => true, 'count' => $count]);
    }


    private function require_login() {
        if (!$this->session->userdata('logged_in')) {
            $this->session->set_flashdata('error', 'Bạn cần đăng nhập để thực hiện thao tác này.');
            redirect('auth');
            exit;
        }
    }

    // Trang quản lý đơn hàng (tab Mua + Bán)
    public function index() {
        $this->require_login();
        $user_id = $this->session->userdata('user_id');

        $data['orders_as_buyer']  = $this->Order_model->get_orders_as_buyer($user_id);
        $data['orders_as_seller'] = $this->Order_model->get_orders_as_seller($user_id);
        $data['unread_count']     = $this->Message_model->count_unread($user_id);
        $data['pending_count']    = $this->Order_model->count_action_required($user_id);
        $data['active_tab']       = $this->input->get('tab') ?: 'buy';

        $this->load->view('partials/header', $data);
        $this->load->view('orders/index', $data);
        $this->load->view('partials/footer');
    }

    // Chi tiết đơn hàng
    public function detail($id) {
        $this->require_login();
        $user_id = $this->session->userdata('user_id');
        $order   = $this->Order_model->get_order_by_id($id);

        if (!$order) { show_404(); }

        // Chỉ người liên quan hoặc admin mới xem được
        if ($order['seller_id'] != $user_id && $order['buyer_id'] != $user_id && $this->session->userdata('role') !== 'admin') {
            show_error('Bạn không có quyền xem đơn hàng này.', 403);
        }

        // Tự động đổi mã OTP nếu đã hết hạn (> 5 phút) và trạng thái đang là processing (chỉ thực hiện khi người mua xem đơn)
        if ($order['status'] === 'processing' && $order['buyer_id'] == $user_id) {
            $needs_regenerate = false;
            if (empty($order['otp_created_at'])) {
                $needs_regenerate = true;
            } else {
                $created_time = strtotime($order['otp_created_at']);
                if ((time() - $created_time) > 300) {
                    $needs_regenerate = true;
                }
            }

            if ($needs_regenerate) {
                $new_code = Order_model::new_handover_code();
                $this->db->where('id', $id)->where('status', 'processing')->update('orders', $new_code);
                $order = $new_code + $order; // Cập nhật lại thông tin để hiển thị ngoài view
            }
        }

        // Người bán không bao giờ được nhận mã QR/OTP, kể cả ẩn trong mã nguồn HTML
        $data['order']        = Order_model::hide_handover_code($order, $user_id);
        $data['is_seller']    = ($order['seller_id'] == $user_id);
        $data['is_buyer']     = ($order['buyer_id']  == $user_id);
        $data['unread_count'] = $this->Message_model->count_unread($user_id);
        $data['pending_count']= $this->Order_model->count_action_required($user_id);

        $this->load->view('partials/header', $data);
        $this->load->view('orders/detail', $data);
        $this->load->view('partials/footer');
    }

    // Người mua gửi yêu cầu mua
    public function request_buy($post_id) {
        $this->require_login();
        $buyer_id = $this->session->userdata('user_id');
        $post     = $this->Trade_model->get_post_by_id($post_id);

        if (!$post) { show_404(); }

        // Không tự mua của chính mình
        if ($post['user_id'] == $buyer_id) {
            $this->session->set_flashdata('error', 'Bạn không thể mua sách của chính mình!');
            redirect('trade/detail/' . $post_id);
            return;
        }

        // Sách phải còn hàng
        if ($post['status'] !== 'available') {
            $this->session->set_flashdata('error', 'Sách này đã hết hàng!');
            redirect('trade/detail/' . $post_id);
            return;
        }

        // Kiểm tra đã có đơn đang chờ chưa
        if ($this->Order_model->has_active_order($post_id, $buyer_id)) {
            $this->session->set_flashdata('error', 'Bạn đã có yêu cầu mua đang chờ xử lý cho sách này!');
            redirect('trade/detail/' . $post_id);
            return;
        }

        $qty  = max(1, (int) $this->input->post('quantity'));
        $note = $this->input->post('note', TRUE);

        // Kiểm tra số lượng yêu cầu không vượt quá tồn kho
        if ($qty > (int)$post['quantity']) {
            $this->session->set_flashdata('error', 'Số lượng yêu cầu vượt quá số sách còn lại (' . $post['quantity'] . ' cuốn)!');
            redirect('trade/detail/' . $post_id);
            return;
        }

        $order_id = $this->Order_model->create_order([
            'post_id'   => $post_id,
            'seller_id' => $post['user_id'],
            'buyer_id'  => $buyer_id,
            'quantity'  => $qty,
            'unit_price'=> $post['price'],
            'note'      => $note,
        ]);

        // Gửi thông báo cho người bán qua tin nhắn tự động
        $buyer_name = $this->session->userdata('full_name');
        $this->Message_model->send_message([
            'sender_id'   => $buyer_id,
            'receiver_id' => $post['user_id'],
            'post_id'     => $post_id,
            'content'     => "📦 [{$buyer_name}] vừa gửi yêu cầu mua [{$qty} cuốn] sách \"{$post['title']}\". Vào trang Đơn hàng để xác nhận: " . site_url('orders/detail/' . $order_id),
        ]);

        $this->session->set_flashdata('success', '✅ Gửi yêu cầu mua thành công! Vui lòng chờ người bán xác nhận.');
        redirect('orders?tab=buy');
    }

    // Người bán xác nhận đơn
    public function confirm($order_id) {
        $this->require_login();
        $seller_id = $this->session->userdata('user_id');
        $order     = $this->Order_model->get_order_by_id($order_id);

        if (!$order || $order['seller_id'] != $seller_id) {
            $this->session->set_flashdata('error', 'Không thể xác nhận đơn hàng này!');
            redirect('orders?tab=sell');
            return;
        }

        // Kiểm tra kho, trừ kho và đổi trạng thái trong cùng một transaction
        $result = $this->Order_model->confirm_order($order_id, $seller_id);
        if ($result !== TRUE) {
            $this->session->set_flashdata('error', $result);
            redirect('orders?tab=sell');
            return;
        }

        // Thông báo cho người mua
        $seller_name = $this->session->userdata('full_name');
        $this->Message_model->send_message([
            'sender_id'   => $seller_id,
            'receiver_id' => $order['buyer_id'],
            'post_id'     => $order['post_id'],
            'content'     => "✅ [{$seller_name}] đã xác nhận đơn hàng \"{$order['post_title']}\". Vui lòng liên hệ để thỏa thuận thời gian và địa điểm giao nhận sách. Xem chi tiết: " . site_url('orders/detail/' . $order_id),
        ]);

        // Realtime: thông báo cho người mua biết đơn đã được xác nhận
        $this->trigger_pusher_order($order['buyer_id'], "✅ {$seller_name} đã xác nhận đơn hàng \"{$order['post_title']}\"! Vào thanh toán ngay.", $order_id);

        $this->session->set_flashdata('success', 'Đã xác nhận đơn! Liên hệ với người mua để hẹn giao sách.');
        redirect('orders?tab=sell');
    }

    // Người bán từ chối đơn
    public function reject($order_id) {
        $this->require_login();
        $seller_id    = $this->session->userdata('user_id');
        $order        = $this->Order_model->get_order_by_id($order_id);
        $reject_reason= $this->input->post('reject_reason', TRUE) ?: 'Người bán từ chối.';

        if (!$order || $order['seller_id'] != $seller_id || $order['status'] !== 'pending') {
            $this->session->set_flashdata('error', 'Không thể từ chối đơn hàng này!');
            redirect('orders?tab=sell');
            return;
        }

        $result = $this->Order_model->cancel_order($order_id, ['pending'], 'rejected', ['reject_reason' => $reject_reason]);
        if ($result !== TRUE) {
            $this->session->set_flashdata('error', $result);
            redirect('orders?tab=sell');
            return;
        }

        // Thông báo người mua
        $this->Message_model->send_message([
            'sender_id'   => $seller_id,
            'receiver_id' => $order['buyer_id'],
            'post_id'     => $order['post_id'],
            'content'     => "❌ Đơn hàng \"{$order['post_title']}\" đã bị từ chối. Lý do: {$reject_reason}",
        ]);

        $this->trigger_pusher_order($order['buyer_id'], 'Người bán đã từ chối yêu cầu mua của bạn.', $order_id);
        $this->session->set_flashdata('success', 'Đã từ chối đơn hàng.');
        redirect('orders?tab=sell');
    }

    // =========================================================================
    // THANH TOÁN (PAYMENT FLOW)
    // =========================================================================

    // Màn hình chọn phương thức thanh toán cho người mua
    public function checkout($order_id) {
        $this->require_login();
        $buyer_id = $this->session->userdata('user_id');
        $order    = $this->Order_model->get_order_by_id($order_id);

        if (!$order || $order['buyer_id'] != $buyer_id || $order['status'] !== 'confirmed') {
            $this->session->set_flashdata('error', 'Đơn hàng không hợp lệ hoặc không ở trạng thái chờ thanh toán.');
            redirect('orders?tab=buy');
            return;
        }

        if ($order['payment_status'] === 'paid') {
            $this->session->set_flashdata('success', 'Đơn hàng này đã được thanh toán!');
            redirect('orders?tab=buy');
            return;
        }

        $this->load->model('Wallet_model');
        $data['wallet'] = $this->Wallet_model->get_or_create_wallet($buyer_id);
        $data['order']  = $order;
        $data['total_amount'] = $order['price'] * $order['quantity'];
        $data['unread_count'] = $this->Message_model->count_unread($buyer_id);

        $this->load->view('partials/header', $data);
        $this->load->view('orders/checkout', $data);
        $this->load->view('partials/footer');
    }

    // Xử lý thanh toán / chọn phương thức
    public function process_checkout($order_id) {
        $this->require_login();
        $buyer_id = $this->session->userdata('user_id');
        $order    = $this->Order_model->get_order_by_id($order_id);
        $method   = $this->input->post('payment_method', TRUE);

        if (!$order || $order['buyer_id'] != $buyer_id || $order['status'] !== 'confirmed') {
            $this->session->set_flashdata('error', 'Đơn hàng không hợp lệ để thanh toán.');
            redirect('orders?tab=buy');
            return;
        }

        if (!in_array($method, ['wallet', 'cod'])) {
            $this->session->set_flashdata('error', 'Phương thức thanh toán không hợp lệ.');
            redirect('orders/checkout/' . $order_id);
            return;
        }

        $amount = $order['price'] * $order['quantity'];
        $buyer_name = $this->session->userdata('full_name');

        // Khóa đơn, tạm giữ tiền (nếu trả bằng ví) và tạo mã giao nhận trong cùng một transaction
        $result = $this->Order_model->checkout_order($order_id, $buyer_id, $method);
        if ($result !== TRUE) {
            $this->session->set_flashdata('error', $result);
            redirect('orders/checkout/' . $order_id);
            return;
        }

        if ($method === 'wallet') {
            $content = "💰 [{$buyer_name}] đã thanh toán thành công " . number_format($amount, 0, ',', '.') . "đ qua Ví HCMUEPay. Hệ thống đã tạm giữ số tiền này an toàn. Vui lòng tiến hành bàn giao sách cho người mua.";
            $notice  = "💰 {$buyer_name} đã thanh toán qua Ví. Vui lòng chuẩn bị giao sách!";
            $success = '✅ Đã thanh toán! Vui lòng chờ người bán giao hàng.';
        } else {
            $content = "🤝 [{$buyer_name}] đã chọn Giao dịch trực tiếp (COD). Vui lòng chủ động liên hệ với người mua để hẹn thời gian và địa điểm giao nhận sách.";
            $notice  = "🤝 {$buyer_name} đã chọn thanh toán COD (trực tiếp). Vui lòng liên hệ hẹn lịch giao sách!";
            $success = '✅ Đã chốt đơn COD! Vui lòng chờ người bán giao hàng.';
        }

        $this->Message_model->send_message([
            'sender_id'   => $buyer_id,
            'receiver_id' => $order['seller_id'],
            'post_id'     => $order['post_id'],
            'content'     => $content,
        ]);
        // Realtime: báo cho người bán biết người mua đã chọn cách thanh toán
        $this->trigger_pusher_order($order['seller_id'], $notice, $order_id);

        $this->session->set_flashdata('success', $success);
        redirect('orders?tab=buy');
    }


    // Người mua báo tranh chấp
    public function dispute($order_id) {
        $this->require_login();
        $buyer_id = $this->session->userdata('user_id');
        $order    = $this->Order_model->get_order_by_id($order_id);
        $reason   = $this->input->post('dispute_reason', TRUE) ?: 'Chưa nhận được hàng.';

        if (!$order || $order['buyer_id'] != $buyer_id || !in_array($order['status'], ['confirmed', 'processing', 'delivering'])) {
            $this->session->set_flashdata('error', 'Không thể báo cáo đơn hàng này!');
            redirect('orders?tab=buy');
            return;
        }

        $result = $this->Order_model->dispute_order($order_id, $reason);
        if ($result !== TRUE) {
            $this->session->set_flashdata('error', $result);
            redirect('orders?tab=buy');
            return;
        }

        // Thông báo cho người bán
        $buyer_name = $this->session->userdata('full_name');
        $this->Message_model->send_message([
            'sender_id'   => $buyer_id,
            'receiver_id' => $order['seller_id'],
            'post_id'     => $order['post_id'],
            'content'     => "⚠️ [{$buyer_name}] báo vấn đề với đơn hàng \"{$order['post_title']}\". Lý do: {$reason}. Vui lòng liên hệ giải quyết.",
        ]);

        // Realtime: thông báo người bán qua Pusher
        $this->trigger_pusher_order($order['seller_id'], "⚠️ {$buyer_name} báo cáo tranh chấp cho đơn hàng \"{$order['post_title']}\"!", $order_id);

        $this->session->set_flashdata('error', '⚠️ Đã báo tranh chấp. Hãy liên hệ người bán để giải quyết.');
        redirect('orders/detail/' . $order_id);
    }

    // Trang đánh giá sau khi nhận hàng
    public function rate($order_id) {
        $this->require_login();
        $buyer_id = $this->session->userdata('user_id');
        $order    = $this->Order_model->get_order_by_id($order_id);

        if (!$order || $order['buyer_id'] != $buyer_id || $order['status'] !== 'completed') {
            $this->session->set_flashdata('error', 'Bạn chưa thể đánh giá đơn hàng này!');
            redirect('orders?tab=buy');
            return;
        }

        // Kiểm tra đã đánh giá chưa
        $already_rated = $this->Rating_model->has_rated_order($order_id, $buyer_id);

        $data['order']         = $order;
        $data['already_rated'] = $already_rated;
        $data['unread_count']  = $this->Message_model->count_unread($buyer_id);
        $data['pending_count'] = $this->Order_model->count_action_required($buyer_id);

        $this->load->view('partials/header', $data);
        $this->load->view('orders/rate', $data);
        $this->load->view('partials/footer');
    }

    // Gửi đánh giá từ trang rate
    public function submit_rating($order_id) {
        $this->require_login();
        $buyer_id = $this->session->userdata('user_id');
        $order    = $this->Order_model->get_order_by_id($order_id);

        if (!$order || $order['buyer_id'] != $buyer_id || $order['status'] !== 'completed') {
            redirect('orders?tab=buy');
            return;
        }

        if ($this->Rating_model->has_rated_order($order_id, $buyer_id)) {
            $this->session->set_flashdata('error', 'Bạn đã đánh giá đơn hàng này rồi!');
            redirect('orders?tab=buy');
            return;
        }

        $stars = (int) $this->input->post('stars');
        if ($stars < 1 || $stars > 5) {
            $this->session->set_flashdata('error', 'Vui lòng chọn số sao!');
            redirect('orders/rate/' . $order_id);
            return;
        }

        $this->Rating_model->add_rating([
            'reviewer_id' => $buyer_id,
            'seller_id'   => $order['seller_id'],
            'post_id'     => $order['post_id'],
            'order_id'    => $order_id,
            'stars'       => $stars,
            'comment'     => $this->input->post('comment', TRUE),
        ]);

        $this->session->set_flashdata('success', '⭐ Đánh giá của bạn đã được ghi nhận! Cảm ơn bạn.');
        redirect('orders?tab=buy');
    }

    // Hủy đơn (buyer hủy khi pending, seller hủy khi confirmed)
    public function cancel($order_id) {
        $this->require_login();
        $user_id = $this->session->userdata('user_id');
        $order   = $this->Order_model->get_order_by_id($order_id);

        if (!$order) { show_404(); }

        $can_cancel = (
            ($order['buyer_id']  == $user_id && $order['status'] === 'pending') ||
            ($order['seller_id'] == $user_id && in_array($order['status'], ['pending', 'confirmed', 'processing']))
        );

        if (!$can_cancel) {
            $this->session->set_flashdata('error', 'Không thể hủy đơn hàng này!');
            redirect('orders');
            return;
        }

        // Người mua chỉ hủy được khi đơn còn pending; người bán hủy được tới lúc giao sách.
        // Trả kho và hoàn tiền nằm chung một transaction với việc đổi trạng thái.
        $from   = ($order['buyer_id'] == $user_id) ? ['pending'] : ['pending', 'confirmed', 'processing'];
        $result = $this->Order_model->cancel_order($order_id, $from);
        if ($result !== TRUE) {
            $this->session->set_flashdata('error', $result);
            redirect('orders');
            return;
        }
        $was_wallet_paid = ($order['payment_method'] === 'wallet' && $order['payment_status'] === 'paid');

        $other_id  = ($order['buyer_id'] == $user_id) ? $order['seller_id'] : $order['buyer_id'];
        $user_name = $this->session->userdata('full_name');
        $this->Message_model->send_message([
            'sender_id'   => $user_id,
            'receiver_id' => $other_id,
            'post_id'     => $order['post_id'],
            'content'     => "❌ [{$user_name}] đã hủy đơn hàng \"{$order['post_title']}\"." . ($was_wallet_paid ? " Hệ thống đã hoàn tiền lại vào ví." : ""),
        ]);

        // Realtime: thông báo cho bên kia biết đơn bị hủy
        $cancel_msg = "❌ {$user_name} đã hủy đơn hàng \"{$order['post_title']}\"." . ($was_wallet_paid ? ' Tiền đã được hoàn lại vào ví.' : '');
        $this->trigger_pusher_order($other_id, $cancel_msg, $order_id);

        $this->session->set_flashdata('success', 'Đã hủy đơn hàng' . ($was_wallet_paid ? ' và hoàn tiền.' : '.'));
        redirect('orders');
    }


    // Helper gửi sự kiện Pusher cho đơn hàng
    private function trigger_pusher_order($user_id, $message, $order_id) {
        $this->realtime->send_to_user($user_id, 'order-event', [
            'message'  => $message,
            'order_id' => $order_id,
        ]);
    }

    // [AJAX] Người bán nhập OTP hoặc quét QR của người mua để hoàn tất đơn
    public function verify_handover() {
        $this->require_login();

        $seller_id = (int) $this->session->userdata('user_id');
        $order_id  = (int) $this->input->post('order_id');
        $code      = $this->input->post('code');
        $code      = is_string($code) ? trim($code) : '';

        if ($code === '') {
            $this->json(['success' => false, 'message' => 'Mã xác nhận trống!']);
            return;
        }

        // OTP chỉ có 1 triệu khả năng: không giới hạn thì người bán dò được mà không cần giao sách
        if (!$this->rate_limiter->allow('handover', $order_id . '|' . $seller_id, 5, 900)) {
            $this->json(['success' => false, 'message' => 'Bạn đã nhập sai quá 5 lần. Vui lòng đợi 15 phút.']);
            return;
        }

        $order = $this->Order_model->get_order_by_id($order_id);
        if (!$order || (int) $order['seller_id'] !== $seller_id || $order['status'] !== 'processing') {
            $this->json(['success' => false, 'message' => 'Đơn hàng không tồn tại hoặc không ở trạng thái chờ giao sách!']);
            return;
        }

        $matched = hash_equals((string) $order['otp_code'], $code) || hash_equals((string) $order['qr_token'], $code);
        if (empty($order['otp_code']) || empty($order['qr_token']) || !$matched) {
            $this->json(['success' => false, 'message' => 'Mã xác nhận không đúng!']);
            return;
        }

        // Kiểm tra mã OTP/QR hết hạn (5 phút = 300 giây)
        if (empty($order['otp_created_at']) || (time() - strtotime($order['otp_created_at'])) > 300) {
            $this->json(['success' => false, 'message' => 'Mã xác nhận đã hết hạn (quá 5 phút)! Vui lòng yêu cầu người mua tải lại trang để lấy mã mới.']);
            return;
        }

        // Hoàn tất đơn + giải ngân đúng số tiền đang tạm giữ
        $extra  = $order['payment_method'] === 'cod' ? ['payment_status' => 'paid'] : [];
        $result = $this->Order_model->complete_order($order_id, ['processing'], $extra);
        if ($result !== TRUE) {
            $this->json(['success' => false, 'message' => $result]);
            return;
        }
        $this->rate_limiter->clear('handover', $order_id . '|' . $seller_id);

        // Gửi tin nhắn thông báo (chỉ INSERT DB, nhanh)
        $seller_name = $this->session->userdata('full_name');
        $this->Message_model->send_message([
            'sender_id'   => $seller_id,
            'receiver_id' => $order['buyer_id'],
            'post_id'     => $order['post_id'],
            'content'     => "🎉 [$seller_name] đã giao sách thành công. Hãy đánh giá tại: " . site_url('orders/rate/' . $order['id']),
        ]);

        // Realtime: thông báo cho người mua giao dịch đã hoàn tất
        $this->trigger_pusher_order($order['buyer_id'], "🎉 {$seller_name} đã xác nhận bàn giao sách thành công! Hãy đánh giá người bán nhé.", $order['id']);

        $this->json(['success' => true, 'message' => 'Xác nhận giao hàng thành công! Giao dịch hoàn tất.']);
    }

    public function report_seller($order_id) {
        $this->require_login();
        $buyer_id = $this->session->userdata('user_id');
        $order = $this->Order_model->get_order_by_id($order_id);

        if (!$order || $order['buyer_id'] != $buyer_id || $order['status'] !== 'completed') {
            $this->session->set_flashdata('error', 'Không thể báo cáo đơn hàng này!');
            redirect('orders?tab=buy');
            return;
        }

        $reason = trim((string) $this->input->post('report_reason', TRUE));
        if ($reason === '') {
            $this->session->set_flashdata('error', 'Vui lòng mô tả lý do báo cáo!');
            redirect('orders/detail/' . $order_id);
            return;
        }
        // Ghi nhận báo cáo vào bảng user_reports đã được định nghĩa trong database.sql
        $this->db->insert('user_reports', [
            'reporter_id'      => $buyer_id,
            'reported_user_id' => $order['seller_id'],
            'order_id'         => $order_id,
            'reason'           => $reason,
            'status'           => 'pending',
            'created_at'       => date('Y-m-d H:i:s')
        ]);

        $this->session->set_flashdata('success', 'Đã gửi báo cáo thành công. Admin sẽ xem xét.');
        redirect('orders/detail/' . $order_id);
    }


}

<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * REST API Controller — HCMUE BookSwap
 * 
 * Endpoints:
 *   === AUTH ===
 *   POST   /api/auth/login           → Đăng nhập, trả về csrf_token
 *   POST   /api/auth/register        → Đăng ký, gửi OTP về email trường
 *   POST   /api/auth/verify-otp      → Nhập OTP để hoàn tất đăng ký
 *
 * Đăng nhập xong, mọi request làm thay đổi dữ liệu (POST/PUT/DELETE) phải kèm header:
 *   X-CSRF-Token: <csrf_token nhận được lúc đăng nhập>
 * Trang web khác không đọc được token này nên không thể mượn cookie của người dùng để gọi API.
 *
 *   === POSTS (Sách) ===
 *   GET    /api/posts                → Danh sách sách đang bán
 *   GET    /api/posts/search?q=&cat= → Tìm kiếm sách
 *   GET    /api/posts/detail/:id     → Chi tiết sách
 *   POST   /api/posts/create         → Đăng sách mới
 *   DELETE /api/posts/delete/:id     → Xóa sách
 *
 *   === ORDERS (Đơn hàng) ===
 *   GET    /api/orders               → Đơn hàng của tôi
 *   GET    /api/orders/detail/:id    → Chi tiết đơn
 *   POST   /api/orders/request/:id   → Gửi yêu cầu mua
 *   PUT    /api/orders/confirm/:id   → Xác nhận đơn (seller)
 *   PUT    /api/orders/reject/:id    → Từ chối đơn (seller)
 *   PUT    /api/orders/received/:id  → Đã nhận hàng (buyer)
 *   PUT    /api/orders/dispute/:id   → Báo tranh chấp (buyer)
 *   PUT    /api/orders/cancel/:id    → Hủy đơn
 *   POST   /api/orders/rate/:id      → Đánh giá đơn hàng
 *
 *   === SELLER (Sàn người bán) ===
 *   GET    /api/seller/:id           → Thông tin sàn người bán
 *   GET    /api/seller/:id/posts     → Sách của người bán
 *   GET    /api/seller/:id/ratings   → Đánh giá người bán
 */
class Api extends MY_Controller {

    public function __construct() {
        parent::__construct();
        $this->load->model(['Trade_model', 'Order_model', 'Seller_model', 'Rating_model', 'Message_model']);
        $this->load->library(['form_validation', 'session']);
        $this->load->helper('url');
        // Không mở CORS: web dùng chung tên miền nên không cần, còn "Allow-Origin: *" chỉ có lợi cho trang lạ.
    }

    // ── Helper ──────────────────────────────────────────────
    private function _json($data, $code = 200) {
        $this->json($data, $code);
    }

    private function _require_auth() {
        if (!$this->session->userdata('logged_in')) {
            $this->_json(['status' => 401, 'message' => 'Chưa đăng nhập. Vui lòng gọi /api/auth/login trước.'], 401);
            return false;
        }
        return true;
    }

    /** Dùng cho mọi API làm thay đổi dữ liệu: đã đăng nhập + đúng phương thức HTTP + đúng CSRF token. */
    private function _require_write(array $methods) {
        if (!$this->_require_auth()) {
            return false;
        }
        if (!in_array($this->input->method(TRUE), $methods, true)) {
            $this->_json(['status' => 405, 'message' => 'Chỉ chấp nhận ' . implode('/', $methods) . '.'], 405);
            return false;
        }
        $expected = (string) $this->session->userdata('api_token');
        $given    = (string) $this->input->get_request_header('X-CSRF-Token');
        if ($expected === '' || !hash_equals($expected, $given)) {
            $this->_json(['status' => 403, 'message' => 'Thiếu hoặc sai header X-CSRF-Token.'], 403);
            return false;
        }
        return true;
    }

    // PHP chỉ tự đọc body của POST; body của PUT phải lấy bằng input_stream
    private function _body($key) {
        return $this->input->method() === 'post' ? $this->input->post($key, TRUE) : $this->input->input_stream($key, TRUE);
    }

    private function _uid() {
        return (int) $this->session->userdata('user_id');
    }

    // Các hàm đổi trạng thái đơn trả về TRUE hoặc câu báo lỗi
    private function _order_result($result, $success_message) {
        if ($result === TRUE) {
            $this->_json(['status' => 200, 'message' => $success_message]);
        } else {
            $this->_json(['status' => 400, 'message' => $result], 400);
        }
    }

    // ═══════════════════════════════════════════════════════
    //  AUTH
    // ═══════════════════════════════════════════════════════

    public function login() {
        if ($this->input->server('REQUEST_METHOD') !== 'POST') {
            $this->_json(['status' => 405, 'message' => 'Chỉ chấp nhận POST.'], 405); return;
        }
        $this->load->library('account_service');
        $result = $this->account_service->check_login($this->input->post('username'), $this->input->post('password'));
        if (!$result['ok']) {
            $this->_json(['status' => 401, 'message' => $result['message']], 401); return;
        }
        $user = $result['user'];
        $this->start_user_session($user);
        $token = bin2hex(random_bytes(32));
        $this->session->set_userdata('api_token', $token);

        $this->_json(['status' => 200, 'message' => 'Đăng nhập thành công!', 'csrf_token' => $token, 'data' => [
            'id' => $user['id'], 'username' => $user['username'],
            'full_name' => $user['full_name'], 'role' => $user['role']
        ]]);
    }

    // Trước đây API tạo tài khoản ngay, bỏ qua OTP: ai cũng đăng ký được bằng email của sinh viên khác.
    public function register() {
        if ($this->input->server('REQUEST_METHOD') !== 'POST') {
            $this->_json(['status' => 405, 'message' => 'Chỉ chấp nhận POST.'], 405); return;
        }
        $this->load->library('account_service');
        $result = $this->account_service->start_registration([
            'email'            => $this->input->post('email', TRUE),
            'username'         => $this->input->post('username', TRUE),
            'full_name'        => $this->input->post('full_name', TRUE),
            'phone'            => $this->input->post('phone', TRUE),
            'password'         => $this->input->post('password'),
            'confirm_password' => $this->input->post('password'),
        ]);
        $code = $result['ok'] ? 202 : 400;
        $this->_json(['status' => $code, 'message' => $result['message']], $code);
    }

    public function verify_otp() {
        if ($this->input->server('REQUEST_METHOD') !== 'POST') {
            $this->_json(['status' => 405, 'message' => 'Chỉ chấp nhận POST.'], 405); return;
        }
        $this->load->library('account_service');
        $result = $this->account_service->finish_registration($this->input->post('otp'));
        $code = $result['ok'] ? 201 : 400;
        $this->_json(['status' => $code, 'message' => $result['message']], $code);
    }

    // ═══════════════════════════════════════════════════════
    //  POSTS (Sách)
    // ═══════════════════════════════════════════════════════

    public function posts() {
        $posts = $this->Trade_model->get_all_posts();
        $this->_json(['status' => 200, 'total' => count($posts), 'data' => $posts]);
    }

    public function search() {
        $filters = [
            'category_id' => $this->input->get('cat'),
            'keyword'     => $this->input->get('q'),
            'sort_by'     => $this->input->get('sort_by'),
            'condition'   => $this->input->get('condition'),
            'min_price'   => $this->input->get('min_price'),
            'max_price'   => $this->input->get('max_price'),
            'rating'      => $this->input->get('rating'),
            'shop_type'   => $this->input->get('shop_type')
        ];
        $posts = $this->Trade_model->get_all_posts($filters);
        $this->_json(['status' => 200, 'total' => count($posts), 'filters' => $filters, 'data' => $posts]);
    }

    public function detail($id = 0) {
        if ($id <= 0) { $this->_json(['status' => 400, 'message' => 'ID không hợp lệ.'], 400); return; }
        $post = $this->Trade_model->get_post_detail($id);
        if (!$post || !Trade_model::can_view($post, $this->_uid(), $this->session->userdata('role'))) {
            $this->_json(['status' => 404, 'message' => 'Không tìm thấy bài đăng.'], 404); return;
        }
        $this->_json(['status' => 200, 'data' => $post]);
    }

    public function create_post_api() {
        if (!$this->_require_write(['POST'])) return;
        $this->form_validation->set_rules('category_id', 'Danh mục', 'required|integer');
        $this->form_validation->set_rules('title', 'Tiêu đề', 'required|min_length[5]');
        $this->form_validation->set_rules('price', 'Giá', 'required|numeric');
        if (!$this->form_validation->run()) {
            $this->_json(['status' => 400, 'errors' => $this->form_validation->error_array()], 400); return;
        }
        $price = Trade_model::clean_price($this->input->post('price'));
        if ($price === FALSE) {
            $this->_json(['status' => 400, 'message' => 'Giá phải từ 0 đến 99.999.999đ.'], 400); return;
        }
        $this->Trade_model->insert_post([
            'user_id'     => $this->_uid(),
            'category_id' => (int) $this->input->post('category_id'),
            'title'       => $this->input->post('title', TRUE),
            'description' => $this->input->post('description', TRUE),
            'price'       => $price,
            'quantity'    => min(999, max(1, (int) $this->input->post('quantity'))),
            'image_url'   => '',
            'status'      => ($this->session->userdata('role') === 'admin') ? 'available' : 'pending'
        ]);
        // FIX #1: Lấy insert_id() thay vì dùng giá trị trả về (bool) của insert_post()
        $new_id = $this->db->insert_id();
        $this->_json(['status' => 201, 'message' => 'Đăng sách thành công!', 'data' => ['id' => $new_id]], 201);
    }

    public function delete_post_api($id = 0) {
        if (!$this->_require_write(['DELETE'])) return;
        $post = $this->Trade_model->get_post_by_id($id);
        if (!$post) { $this->_json(['status' => 404, 'message' => 'Không tìm thấy bài đăng.'], 404); return; }
        if ($post['user_id'] != $this->_uid() && $this->session->userdata('role') !== 'admin') {
            $this->_json(['status' => 403, 'message' => 'Không có quyền xóa bài này.'], 403); return;
        }
        if ($this->Trade_model->has_live_or_finished_orders($id)) {
            $this->_json(['status' => 409, 'message' => 'Bài này đã có đơn hàng nên không xóa được.'], 409); return;
        }
        $this->Trade_model->delete_post($id);
        $this->_json(['status' => 200, 'message' => 'Xóa thành công.']);
    }

    // ═══════════════════════════════════════════════════════
    //  ORDERS (Đơn hàng)
    // ═══════════════════════════════════════════════════════

    public function orders_list() {
        if (!$this->_require_auth()) return;
        $uid = $this->_uid();
        $this->_json(['status' => 200, 'data' => [
            'as_buyer'  => $this->Order_model->get_orders_as_buyer($uid),
            // Bỏ mã QR/OTP khỏi dữ liệu trả cho người bán
            'as_seller' => array_map(function ($order) use ($uid) {
                return Order_model::hide_handover_code($order, $uid);
            }, $this->Order_model->get_orders_as_seller($uid)),
        ]]);
    }

    public function order_detail($id = 0) {
        if (!$this->_require_auth()) return;
        $order = $this->Order_model->get_order_by_id($id);
        if (!$order) { $this->_json(['status' => 404, 'message' => 'Đơn hàng không tồn tại.'], 404); return; }
        $uid = $this->_uid();
        if ($order['seller_id'] != $uid && $order['buyer_id'] != $uid) {
            $this->_json(['status' => 403, 'message' => 'Không có quyền xem đơn này.'], 403); return;
        }
        $this->_json(['status' => 200, 'data' => Order_model::hide_handover_code($order, $uid)]);
    }

    public function order_request($post_id = 0) {
        if (!$this->_require_write(['POST'])) return;
        $uid  = $this->_uid();
        $post = $this->Trade_model->get_post_by_id($post_id);
        if (!$post) { $this->_json(['status' => 404, 'message' => 'Bài đăng không tồn tại.'], 404); return; }
        if ($post['user_id'] == $uid) { $this->_json(['status' => 400, 'message' => 'Không thể mua sách của chính mình.'], 400); return; }
        if ($post['status'] !== 'available') { $this->_json(['status' => 400, 'message' => 'Sách đã hết hàng.'], 400); return; }
        if ($this->Order_model->has_active_order($post_id, $uid)) {
            $this->_json(['status' => 409, 'message' => 'Bạn đã có đơn đang chờ cho sách này.'], 409); return;
        }
        $qty = max(1, (int) $this->input->post('quantity'));
        if ($qty > (int) $post['quantity']) {
            $this->_json(['status' => 400, 'message' => 'Số lượng vượt tồn kho (' . $post['quantity'] . ').'], 400); return;
        }
        $order_id = $this->Order_model->create_order([
            'post_id' => $post_id, 'seller_id' => $post['user_id'], 'buyer_id' => $uid,
            'quantity' => $qty, 'unit_price' => $post['price'], 'note' => $this->input->post('note', TRUE),
        ]);
        $this->_json(['status' => 201, 'message' => 'Gửi yêu cầu mua thành công!', 'data' => ['order_id' => $order_id]], 201);
    }

    public function order_confirm($id = 0) {
        if (!$this->_require_write(['PUT', 'POST'])) return;
        $this->_order_result($this->Order_model->confirm_order($id, $this->_uid()), 'Đã xác nhận đơn hàng.');
    }

    public function order_reject($id = 0) {
        if (!$this->_require_write(['PUT', 'POST'])) return;
        $order = $this->Order_model->get_order_by_id($id);
        if (!$order || $order['seller_id'] != $this->_uid()) {
            $this->_json(['status' => 400, 'message' => 'Không thể từ chối đơn này.'], 400); return;
        }
        $reason = $this->_body('reason') ?: 'Người bán từ chối.';
        $this->_order_result($this->Order_model->cancel_order($id, ['pending'], 'rejected', ['reject_reason' => $reason]), 'Đã từ chối đơn hàng.');
    }

    public function order_received($id = 0) {
        if (!$this->_require_write(['PUT', 'POST'])) return;
        $order = $this->Order_model->get_order_by_id($id);
        if (!$order || $order['buyer_id'] != $this->_uid()) {
            $this->_json(['status' => 400, 'message' => 'Không thể xác nhận nhận hàng.'], 400); return;
        }
        $this->_order_result($this->Order_model->complete_order($id, ['delivering']), 'Đã xác nhận nhận hàng! Hãy đánh giá người bán.');
    }

    public function order_dispute($id = 0) {
        if (!$this->_require_write(['PUT', 'POST'])) return;
        $order = $this->Order_model->get_order_by_id($id);
        if (!$order || $order['buyer_id'] != $this->_uid()) {
            $this->_json(['status' => 400, 'message' => 'Không thể báo tranh chấp đơn này.'], 400); return;
        }
        $this->_order_result($this->Order_model->dispute_order($id, $this->_body('reason') ?: 'Chưa nhận được hàng.'), 'Đã báo tranh chấp.');
    }

    public function order_cancel($id = 0) {
        if (!$this->_require_write(['PUT', 'POST'])) return;
        $uid   = $this->_uid();
        $order = $this->Order_model->get_order_by_id($id);
        if (!$order || !in_array($uid, [(int) $order['buyer_id'], (int) $order['seller_id']], true)) {
            $this->_json(['status' => 404, 'message' => 'Đơn không tồn tại.'], 404); return;
        }
        $from = ($order['buyer_id'] == $uid) ? ['pending'] : ['pending', 'confirmed', 'processing'];
        $paid = $order['payment_method'] === 'wallet' && $order['payment_status'] === 'paid';
        $this->_order_result($this->Order_model->cancel_order($id, $from), $paid ? 'Đã hủy đơn hàng và hoàn tiền về ví.' : 'Đã hủy đơn hàng.');
    }

    public function order_rate($id = 0) {
        if (!$this->_require_write(['POST'])) return;
        $uid   = $this->_uid();
        $order = $this->Order_model->get_order_by_id($id);
        if (!$order || $order['buyer_id'] != $uid || $order['status'] !== 'completed') {
            $this->_json(['status' => 400, 'message' => 'Chưa thể đánh giá đơn này.'], 400); return;
        }
        if ($this->Rating_model->has_rated_order($id, $uid)) {
            $this->_json(['status' => 409, 'message' => 'Bạn đã đánh giá đơn này rồi.'], 409); return;
        }
        $stars = (int) $this->input->post('stars');
        if ($stars < 1 || $stars > 5) {
            $this->_json(['status' => 400, 'message' => 'Số sao phải từ 1 đến 5.'], 400); return;
        }
        $this->Rating_model->add_rating([
            'reviewer_id' => $uid, 'seller_id' => $order['seller_id'],
            'post_id' => $order['post_id'], 'order_id' => $id,
            'stars' => $stars, 'comment' => $this->input->post('comment', TRUE),
        ]);
        $this->_json(['status' => 201, 'message' => 'Đánh giá thành công!'], 201);
    }

    // ═══════════════════════════════════════════════════════
    //  SELLER (Sàn người bán)
    // ═══════════════════════════════════════════════════════

    public function seller_info($id = 0) {
        $seller = $this->Seller_model->get_seller_info($id);
        if (!$seller) { $this->_json(['status' => 404, 'message' => 'Người bán không tồn tại.'], 404); return; }
        $stats = $this->Seller_model->get_stats($id);
        $this->_json(['status' => 200, 'data' => ['seller' => $seller, 'stats' => $stats]]);
    }

    public function seller_posts($id = 0) {
        $this->_json(['status' => 200, 'data' => [
            'active' => $this->Seller_model->get_active_posts($id),
            'sold'   => $this->Seller_model->get_sold_posts($id),
        ]]);
    }

    public function seller_ratings($id = 0) {
        $this->_json(['status' => 200, 'data' => $this->Seller_model->get_ratings($id)]);
    }
}

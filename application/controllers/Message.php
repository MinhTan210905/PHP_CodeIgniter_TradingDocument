<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * @property CI_Session $session
 * @property CI_Input $input
 * @property Message_model $Message_model
 * @property Auth_model $Auth_model
 */
class Message extends MY_Controller {

    protected $post_only = [
        'send', 'send_ajax', 'send_meetup_ajax', 'respond_meetup_ajax',
        'toggle_pin_ajax', 'toggle_mute_ajax', 'delete_chat_ajax', 'mark_read_ajax',
    ];

    public function __construct() {
        parent::__construct();
        $this->load->model(['Message_model', 'Auth_model']);
        $this->load->library(['session', 'realtime', 'rate_limiter']);
        $this->load->helper(['url']);
    }

    private function require_login() {
        if (!$this->session->userdata('logged_in')) {
            redirect('auth');
        }
        // Các hàm AJAX trong file này dùng echo json_encode: khai báo đúng kiểu để trình duyệt không hiểu nhầm là HTML
        if ($this->input->is_ajax_request()) {
            $this->output->set_content_type('application/json', 'utf-8');
        }
    }

    // Trigger sự kiện Pusher WebSocket
    private function trigger_pusher_message($msg_id, $event = 'new-message', $notify_sender = false) {
        $msg = $this->Message_model->get_message_by_id($msg_id);
        if (!$msg) return;

        $this->realtime->send_to_user($msg['receiver_id'], $event, ['message' => $msg]);
        // Nếu cần thông báo lại cho cả người gửi (thường dùng khi cập nhật trạng thái)
        if ($notify_sender) {
            $this->realtime->send_to_user($msg['sender_id'], $event, ['message' => $msg]);
        }
    }

    /**
     * Kiểm tra chung trước khi gửi tin nhắn hoặc lịch hẹn.
     * @return string|null  Câu báo lỗi, hoặc NULL nếu gửi được.
     */
    private function sending_problem($receiver_id, $content) {
        $me = (int) $this->session->userdata('user_id');
        if (trim((string) $content) === '' || !$receiver_id) {
            return 'Nội dung trống!';
        }
        if (mb_strlen($content, 'UTF-8') > 2000) {
            return 'Tin nhắn dài tối đa 2000 ký tự!';
        }
        if ($receiver_id === $me || !$this->Auth_model->get_user_by_id($receiver_id)) {
            return 'Người nhận không hợp lệ!';
        }
        if (!$this->rate_limiter->allow('message', $me, 30, 60)) {
            return 'Bạn gửi quá nhanh. Vui lòng đợi một phút!';
        }
        return NULL;
    }

    // ID bài đăng gắn kèm tin nhắn, hoặc NULL nếu bài không tồn tại
    private function attached_post_id() {
        $post_id = (int) $this->input->post('post_id');
        return $post_id && $this->db->where('id', $post_id)->count_all_results('posts') ? $post_id : NULL;
    }

    // Hộp thư đến
    public function inbox() {
        $this->require_login();
        $user_id = $this->session->userdata('user_id');

        $data['conversations'] = $this->Message_model->get_conversations($user_id);
        $data['unread_count']  = $this->Message_model->count_unread($user_id);

        $this->load->view('partials/header', $data);
        $this->load->view('messages/inbox', $data);
        $this->load->view('partials/footer');
    }

    // Xem hội thoại với 1 người
    public function conversation($other_id) {
        $this->require_login();
        $user_id    = $this->session->userdata('user_id');
        $other_user = $this->Auth_model->get_user_by_id($other_id);

        if (!$other_user) { show_404(); }

        // Đánh dấu đã đọc
        $this->Message_model->mark_as_read($other_id, $user_id);

        $data['messages']      = $this->Message_model->get_conversation($user_id, $other_id);
        $data['other_user']    = $other_user;
        $data['unread_count']  = $this->Message_model->count_unread($user_id);

        $this->load->view('partials/header', $data);
        $this->load->view('messages/conversation', $data);
        $this->load->view('partials/footer');
    }

    // Gửi tin nhắn
    public function send() {
        $this->require_login();
        $sender_id   = $this->session->userdata('user_id');
        $receiver_id = (int) $this->input->post('receiver_id');
        $content     = trim((string) $this->input->post('content', TRUE));
        $post_id     = $this->attached_post_id();

        if ($this->sending_problem($receiver_id, $content) !== NULL) {
            redirect('message/inbox');
            return;
        }

        $this->Message_model->send_message([
            'sender_id'   => $sender_id,
            'receiver_id' => $receiver_id,
            'post_id'     => $post_id,
            'content'     => $content,
            'is_read'     => 0
        ]);

        $new_id = $this->db->insert_id();

        // Kích hoạt thông báo real-time qua Pusher
        $this->trigger_pusher_message($new_id);

        redirect('message/conversation/' . $receiver_id);
    }

    // [AJAX] Gửi tin nhắn — trả về JSON
    public function send_ajax() {
        $this->require_login();
        if (!$this->input->is_ajax_request()) { show_404(); }

        $sender_id   = $this->session->userdata('user_id');
        $receiver_id = (int) $this->input->post('receiver_id');
        $content     = trim((string) $this->input->post('content', TRUE));
        $post_id     = $this->attached_post_id();

        if ($problem = $this->sending_problem($receiver_id, $content)) {
            echo json_encode(['status' => 'error', 'message' => $problem]);
            return;
        }

        $this->Message_model->send_message([
            'sender_id'   => $sender_id,
            'receiver_id' => $receiver_id,
            'post_id'     => $post_id,
            'content'     => $content,
            'is_read'     => 0
        ]);

        $new_id = $this->db->insert_id();
        
        // Kích hoạt thông báo real-time qua Pusher
        $this->trigger_pusher_message($new_id);
        
        echo json_encode(['status' => 'ok', 'id' => $new_id]);
    }

    // [AJAX] Lấy các tin nhắn MỚI hơn after_id — dùng để poll realtime
    public function poll_messages($other_id) {
        $this->require_login();
        if (!$this->input->is_ajax_request()) { show_404(); }

        $user_id  = $this->session->userdata('user_id');
        $after_id = (int)$this->input->get('after_id');

        // Đánh dấu đã đọc luôn
        $this->Message_model->mark_as_read($other_id, $user_id);

        $msgs = $this->Message_model->get_new_messages($user_id, $other_id, $after_id);

        echo json_encode(['status' => 'ok', 'messages' => $msgs]);
    }

    // [AJAX] Lấy tổng số tin nhắn chưa đọc của user hiện tại
    public function total_unread() {
        if (!$this->session->userdata('logged_in')) {
            echo json_encode(['status' => 'error', 'count' => 0]);
            return;
        }
        $user_id = $this->session->userdata('user_id');
        $count = $this->Message_model->count_unread($user_id);
        echo json_encode(['status' => 'ok', 'count' => $count]);
    }

    // [AJAX] Bật/tắt ghim cuộc hội thoại
    public function toggle_pin_ajax($other_id) {
        $this->require_login();
        if (!$this->input->is_ajax_request()) { show_404(); }

        $user_id = $this->session->userdata('user_id');
        $new_val = $this->Message_model->toggle_pin($user_id, $other_id);

        echo json_encode([
            'status' => 'ok',
            'is_pinned' => $new_val,
            'message' => $new_val ? 'Đã ghim cuộc hội thoại thành công!' : 'Đã bỏ ghim cuộc hội thoại thành công!'
        ]);
    }

    // [AJAX] Bật/tắt tắt tiếng cuộc hội thoại
    public function toggle_mute_ajax($other_id) {
        $this->require_login();
        if (!$this->input->is_ajax_request()) { show_404(); }

        $user_id = $this->session->userdata('user_id');
        $new_val = $this->Message_model->toggle_mute($user_id, $other_id);

        echo json_encode([
            'status' => 'ok',
            'is_muted' => $new_val,
            'message' => $new_val ? 'Đã tắt thông báo cuộc hội thoại!' : 'Đã bật thông báo cuộc hội thoại!'
        ]);
    }

    // [AJAX] Xóa mềm cuộc hội thoại (Soft Delete)
    public function delete_chat_ajax($other_id) {
        $this->require_login();
        if (!$this->input->is_ajax_request()) { show_404(); }

        $user_id = $this->session->userdata('user_id');
        $this->Message_model->soft_delete_conversation($user_id, $other_id);

        // Đồng thời đánh dấu đã đọc các tin nhắn cũ để giảm badge đếm
        $this->Message_model->mark_as_read($other_id, $user_id);

        echo json_encode([
            'status' => 'ok',
            'message' => 'Đã xóa cuộc hội thoại thành công!'
        ]);
    }

    // [AJAX] Đánh dấu đã đọc cuộc hội thoại trực tiếp
    public function mark_read_ajax($other_id) {
        $this->require_login();
        if (!$this->input->is_ajax_request()) { show_404(); }

        $user_id = $this->session->userdata('user_id');
        $this->Message_model->mark_as_read($other_id, $user_id);

        echo json_encode([
            'status' => 'ok',
            'message' => 'Đã đánh dấu đã đọc thành công!'
        ]);
    }

    // [AJAX] Lấy danh sách cuộc hội thoại của user hiện tại
    public function get_conversations_ajax() {
        $this->require_login();
        if (!$this->input->is_ajax_request()) { show_404(); }

        $user_id = $this->session->userdata('user_id');
        $conversations = $this->Message_model->get_conversations($user_id);
        
        foreach($conversations as &$conv) {
            $conv['avatar_url'] = (!empty($conv['avatar']) && file_exists(FCPATH . $conv['avatar'])) ? base_url($conv['avatar']) : '';
            $conv['initial'] = strtoupper(substr($conv['full_name'] ?: $conv['username'], 0, 1));
            $conv['time_str'] = date('H:i d/m', strtotime($conv['created_at']));
            $conv['content_escaped'] = htmlspecialchars($conv['content']);
            $conv['full_name_escaped'] = htmlspecialchars($conv['full_name'] ?: $conv['username']);
            $conv['post_title_escaped'] = htmlspecialchars($conv['post_title'] ?: '');
        }
        
        echo json_encode(['status' => 'ok', 'conversations' => $conversations]);
    }

    // [AJAX] Lấy danh sách tin nhắn của 1 cuộc hội thoại
    public function get_messages_ajax($other_id) {
        $this->require_login();
        if (!$this->input->is_ajax_request()) { show_404(); }

        $user_id = $this->session->userdata('user_id');
        
        // Đánh dấu đã đọc luôn
        $this->Message_model->mark_as_read($other_id, $user_id);
        
        $messages = $this->Message_model->get_conversation($user_id, $other_id);
        $other_user = $this->Auth_model->get_user_by_id($other_id);
        if (!$other_user) { show_404(); }
        
        echo json_encode([
            'status' => 'ok',
            'messages' => $messages,
            'other_user' => [
                'id' => $other_user['id'],
                'full_name' => htmlspecialchars($other_user['full_name'] ?: $other_user['username']),
                'avatar_url' => (!empty($other_user['avatar']) && file_exists(FCPATH . $other_user['avatar'])) ? base_url($other_user['avatar']) : ''
            ]
        ]);
    }

    // [AJAX] Gửi yêu cầu hẹn gặp giao nhận sách
    public function send_meetup_ajax() {
        $this->require_login();
        if (!$this->input->is_ajax_request()) { show_404(); }

        $sender_id   = $this->session->userdata('user_id');
        $receiver_id = (int) $this->input->post('receiver_id');
        $post_id     = $this->attached_post_id();
        $location    = trim((string) $this->input->post('location', TRUE));
        $date        = trim((string) $this->input->post('date'));
        $time        = trim((string) $this->input->post('time'));

        if (empty($receiver_id) || empty($location) || empty($date) || empty($time)) {
            echo json_encode(['status' => 'error', 'message' => 'Vui lòng nhập đầy đủ thông tin lịch hẹn!']);
            return;
        }

        if ($problem = $this->sending_problem($receiver_id, $location)) {
            echo json_encode(['status' => 'error', 'message' => $problem]);
            return;
        }

        // Tạo chuỗi DATETIME (YYYY-MM-DD HH:MM:00)
        $meetup_time = $date . ' ' . $time . ':00';
        $parsed = DateTime::createFromFormat('Y-m-d H:i:s', $meetup_time);
        if (!$parsed || $parsed->format('Y-m-d H:i:s') !== $meetup_time || mb_strlen($location, 'UTF-8') > 255) {
            echo json_encode(['status' => 'error', 'message' => 'Thời gian hoặc địa điểm hẹn không hợp lệ!']);
            return;
        }

        $this->Message_model->send_message([
            'sender_id'       => $sender_id,
            'receiver_id'     => $receiver_id,
            'post_id'         => $post_id,
            'content'         => 'Đã gửi một yêu cầu hẹn gặp.',
            'message_type'    => 'meetup',
            'meetup_location' => $location,
            'meetup_time'     => $meetup_time,
            'meetup_status'   => 'pending',
            'is_read'         => 0
        ]);

        $new_id = $this->db->insert_id();
        
        // Kích hoạt thông báo real-time qua Pusher
        $this->trigger_pusher_message($new_id, 'new-message', false);
        
        echo json_encode(['status' => 'ok', 'id' => $new_id]);
    }

    // [AJAX] Phản hồi lịch hẹn (Chấp nhận / Từ chối)
    public function respond_meetup_ajax() {
        $this->require_login();
        if (!$this->input->is_ajax_request()) { show_404(); }

        $user_id   = $this->session->userdata('user_id');
        $msg_id    = (int)$this->input->post('message_id');
        $action    = $this->input->post('action'); // 'accepted' or 'rejected'

        if (!in_array($action, ['accepted', 'rejected'])) {
            echo json_encode(['status' => 'error', 'message' => 'Hành động không hợp lệ!']);
            return;
        }

        $msg = $this->Message_model->get_message_by_id($msg_id);
        
        if (!$msg) {
            echo json_encode(['status' => 'error', 'message' => 'Không tìm thấy lịch hẹn!']);
            return;
        }

        // Chỉ người nhận lời hẹn mới có quyền phản hồi
        if ($msg['receiver_id'] != $user_id) {
            echo json_encode(['status' => 'error', 'message' => 'Bạn không có quyền thực hiện hành động này!']);
            return;
        }

        if ($msg['meetup_status'] != 'pending') {
            echo json_encode(['status' => 'error', 'message' => 'Lịch hẹn này đã được phản hồi trước đó!']);
            return;
        }

        // Cập nhật trạng thái
        $this->Message_model->update_meetup_status($msg_id, $action);

        // Kích hoạt Pusher báo trạng thái mới (cho CẢ NGƯỜI GỬI và NGƯỜI NHẬN để update UI)
        $this->trigger_pusher_message($msg_id, 'update-message', true);

        // Gửi thêm một tin nhắn tự động từ hệ thống để thông báo vào chat
        $full_name = $this->session->userdata('full_name');
        $status_vn = ($action == 'accepted') ? 'CHẤP NHẬN' : 'TỪ CHỐI';
        $time_str  = date('H:i d/m/Y', strtotime($msg['meetup_time']));
        $sys_content = "Hệ thống: $full_name đã $status_vn lịch hẹn tại " . $msg['meetup_location'] . " lúc $time_str.";

        $this->Message_model->send_message([
            'sender_id'       => $user_id, // Gửi lại cho người kia
            'receiver_id'     => $msg['sender_id'],
            'post_id'         => $msg['post_id'],
            'content'         => $sys_content,
            'message_type'    => 'text',
            'is_read'         => 0
        ]);
        $sys_new_id = $this->db->insert_id();
        $this->trigger_pusher_message($sys_new_id, 'new-message', false);

        echo json_encode(['status' => 'ok']);
    }
}

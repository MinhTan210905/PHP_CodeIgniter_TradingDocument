<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Gửi thông báo realtime qua Pusher.
 *
 * Mỗi người dùng có một kênh RIÊNG TƯ "private-user-{id}". Pusher chỉ cho nghe kênh "private-"
 * khi máy chủ ký xác nhận (xem controllers/Realtime_auth.php), nên không ai nghe lén được tin nhắn của
 * người khác. Khóa bí mật chỉ nằm trong file .env, không bao giờ viết vào code.
 *
 * Chưa cấu hình Pusher thì web vẫn chạy: trang tự hỏi lại máy chủ mỗi 10-15 giây.
 */
class Realtime {

    public function key()     { return env_value('PUSHER_KEY', env_value('PUSHER_APP_KEY')); }
    public function cluster() { return env_value('PUSHER_CLUSTER', env_value('PUSHER_APP_CLUSTER', 'ap1')); }
    private function secret() { return env_value('PUSHER_SECRET', env_value('PUSHER_APP_SECRET')); }

    public function is_configured() {
        return $this->key() !== '' && $this->secret() !== '' && env_value('PUSHER_APP_ID') !== '';
    }

    public static function channel($user_id) {
        return 'private-user-' . (int) $user_id;
    }

    /** Chữ ký cho phép trình duyệt $socket_id nghe kênh $channel (theo tài liệu của Pusher). */
    public function sign($socket_id, $channel) {
        return $this->key() . ':' . hash_hmac('sha256', $socket_id . ':' . $channel, $this->secret());
    }

    public function send_to_user($user_id, $event, array $payload) {
        $autoload = FCPATH . 'vendor/autoload.php';
        if (!$this->is_configured() || !file_exists($autoload)) {
            return;
        }
        try {
            require_once $autoload;
            $pusher = new Pusher\Pusher($this->key(), $this->secret(), env_value('PUSHER_APP_ID'), [
                'cluster' => $this->cluster(),
                'useTLS'  => TRUE,
                'timeout' => 2, // Hạn chế treo request trên hosting miễn phí (InfinityFree)
            ]);
            $pusher->trigger(self::channel($user_id), $event, $payload);
        } catch (\Throwable $e) {
            log_message('error', 'Pusher error: ' . $e->getMessage());
        }
    }
}

<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Giới hạn số lần thử (chống dò mật khẩu, dò OTP, spam email, đốt tiền AI).
 *
 * Mỗi lần thử là một dòng trong bảng security_attempts. Ghi trước rồi mới đếm, nên gửi
 * hàng loạt request cùng lúc cũng không lách được. Bộ đếm nằm ở database chứ không nằm trong
 * session, vì kẻ tấn công chỉ cần xóa cookie là có session mới.
 */
class Rate_limiter {

    private $CI;

    public function __construct() {
        $this->CI =& get_instance();
    }

    /**
     * Ghi nhận một lần thử và cho biết còn được phép hay không.
     * @param string $bucket  Loại thao tác, ví dụ 'login'
     * @param string $who     Ai đang thử: email, IP, id đơn hàng...
     */
    public function allow($bucket, $who, $max, $window_seconds) {
        $now = time();
        $key = $this->key($who);
        $this->CI->db->insert('security_attempts', [
            'bucket' => $bucket, 'who' => $key, 'created_at' => $now,
        ]);
        $count = $this->CI->db->where('bucket', $bucket)
                              ->where('who', $key)
                              ->where('created_at >', $now - $window_seconds)
                              ->count_all_results('security_attempts');

        // Thỉnh thoảng dọn các dòng cũ hơn 1 ngày để bảng không phình ra
        if (random_int(1, 100) === 1) {
            $this->CI->db->where('created_at <', $now - 86400)->delete('security_attempts');
        }
        return $count <= $max;
    }

    /** Xóa bộ đếm khi người dùng làm đúng (ví dụ đăng nhập thành công). */
    public function clear($bucket, $who) {
        $this->CI->db->where('bucket', $bucket)->where('who', $this->key($who))->delete('security_attempts');
    }

    /** Lấy lại đúng một lần thử, dùng cho bộ đếm theo IP mà nhiều người dùng chung. */
    public function give_back($bucket, $who) {
        $this->CI->db->where('bucket', $bucket)->where('who', $this->key($who))
                     ->order_by('id', 'DESC')->limit(1)->delete('security_attempts');
    }

    // Lưu dạng băm để bảng này không trở thành danh sách email/IP của người dùng
    private function key($who) {
        return hash('sha256', mb_strtolower(trim((string) $who), 'UTF-8'));
    }
}

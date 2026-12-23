<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Đăng nhập, đăng ký và đặt lại mật khẩu. Web (Auth) và REST API (Api) dùng CHUNG lớp này, để không còn
 * chuyện web bắt nhập OTP còn API thì bỏ qua.
 *
 * Các hàm trả về mảng ['ok' => bool, 'message' => string].
 */
class Account_service {

    const EMAIL_DOMAIN     = '@student.hcmue.edu.vn';
    const OTP_LIFETIME     = 300;  // 5 phút
    const OTP_MAX_ATTEMPTS = 5;    // sai 5 lần là hủy mã, phải xin mã mới
    const RESEND_COOLDOWN  = 60;   // giây giữa hai lần gửi lại

    // Mật khẩu ghi công khai trong README và database.sql cho các tài khoản mẫu
    const SAMPLE_PASSWORD = 'password';

    // Mã băm của một chuỗi ngẫu nhiên đã bỏ đi, không ứng với mật khẩu nào
    const DUMMY_HASH = '$2y$10$PBX6wAF161ySLZ70ErsAsOi8GeUZ4gK.syHkFuElUATlJa8Hd6mjm';

    private $CI;

    public function __construct() {
        $this->CI =& get_instance();
        $this->CI->load->model('Auth_model');
        $this->CI->load->library('rate_limiter');
    }

    // =========================================================
    // ĐĂNG NHẬP
    // =========================================================

    /** Kiểm tra tài khoản + mật khẩu. Thành công thì có thêm khóa 'user'. */
    public function check_login($identity, $password) {
        $identity = is_string($identity) ? trim($identity) : '';
        $password = is_string($password) ? $password : '';
        $ip       = $this->CI->input->ip_address();
        $limiter  = $this->CI->rate_limiter;

        // 5 lần / 15 phút cho mỗi cặp tài khoản + IP; 100 lần cho cả IP (wifi trường nhiều người chung IP)
        $account_ok = $limiter->allow('login', $identity . '|' . $ip, 5, 900);
        $ip_ok      = $limiter->allow('login_ip', $ip, 100, 900);
        if (!$account_ok || !$ip_ok) {
            return $this->fail('Bạn đã thử sai quá nhiều lần. Vui lòng đợi 15 phút rồi thử lại.');
        }

        $user = $this->find_user($identity);
        // Không có tài khoản vẫn chạy password_verify với một mã băm giả, để thời gian trả lời như nhau,
        // người ngoài không đo được email nào có tồn tại.
        $hash = $user ? $user['password'] : self::DUMMY_HASH;
        if (!password_verify($password, $hash) || !$user) {
            return $this->fail('Tài khoản hoặc mật khẩu không đúng!');
        }

        $limiter->clear('login', $identity . '|' . $ip);
        $limiter->give_back('login_ip', $ip);

        if (!empty($user['is_banned'])) {
            return $this->fail('Tài khoản của bạn đã bị chặn! Vui lòng liên hệ Admin để biết thêm.');
        }
        if (ENVIRONMENT === 'production' && $user['role'] === 'admin' && $password === self::SAMPLE_PASSWORD) {
            log_message('error', 'Đã chặn đăng nhập admin bằng mật khẩu mẫu công khai trong README.');
            return $this->fail('Tài khoản admin này còn dùng mật khẩu mẫu nên đã bị khóa trên web thật. Xem mục "Trước khi đưa lên mạng" trong README để đổi.');
        }
        if (password_needs_rehash($user['password'], PASSWORD_DEFAULT)) {
            $user['password'] = password_hash($password, PASSWORD_DEFAULT);
            $this->CI->Auth_model->update_user($user['id'], ['password' => $user['password']]);
        }
        return ['ok' => TRUE, 'message' => 'Đăng nhập thành công!', 'user' => $user];
    }

    // Đăng nhập bằng email, username hoặc mã số sinh viên (phần trước @ của email)
    private function find_user($identity) {
        if ($identity === '') {
            return NULL;
        }
        if (strpos($identity, '@') !== FALSE) {
            return $this->CI->Auth_model->get_user_by_email($identity);
        }
        return $this->CI->Auth_model->get_user_by_username($identity)
            ?: $this->CI->Auth_model->get_user_by_email($identity . self::EMAIL_DOMAIN);
    }

    // =========================================================
    // ĐĂNG KÝ (bắt buộc xác minh OTP gửi về email trường)
    // =========================================================

    public function start_registration(array $input) {
        $input     = array_map(function ($v) { return is_string($v) ? trim($v) : ''; }, $input);
        $full_name = $input['full_name'];
        $username  = $input['username'];
        $phone     = $input['phone'];
        $password  = $input['password'];

        if ($input['email'] === '' || $username === '' || $password === '' || $full_name === '') {
            return $this->fail('Vui lòng nhập đầy đủ các trường bắt buộc!');
        }
        if (mb_strlen($full_name, 'UTF-8') < 2 || mb_strlen($full_name, 'UTF-8') > 150) {
            return $this->fail('Họ tên phải từ 2 đến 150 ký tự!');
        }
        if (!preg_match('/^[a-zA-Z0-9._-]{3,50}$/', $username)) {
            return $this->fail('Tên đăng nhập dài 3-50 ký tự, chỉ gồm chữ không dấu, số và các dấu . _ -');
        }
        if ($phone !== '' && !preg_match('/^0[0-9]{9}$/', $phone)) {
            return $this->fail('❌ Số điện thoại phải có đúng 10 chữ số và bắt đầu bằng số 0!');
        }
        $email = strtolower(str_ireplace(self::EMAIL_DOMAIN, '', $input['email'])) . self::EMAIL_DOMAIN;
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->fail('Tên email sinh viên không hợp lệ!');
        }
        if ($password !== $input['confirm_password']) {
            return $this->fail('Mật khẩu xác nhận không khớp!');
        }
        if ($problem = password_problem($password)) {
            return $this->fail($problem);
        }
        if ($taken = $this->already_taken($email, $username)) {
            return $this->fail($taken);
        }

        return $this->send_otp('pending_reg', $email, $full_name, 'đăng ký tài khoản', [
            'full_name'     => $full_name,
            'username'      => $username,
            'email'         => $email,
            'password'      => password_hash($password, PASSWORD_DEFAULT),
            'phone'         => $phone === '' ? NULL : $phone,
            'phone_visible' => 0,
            'role'          => 'user',
        ]);
    }

    public function resend_registration_otp() {
        $pending = $this->CI->session->userdata('pending_reg');
        if (!$pending) {
            return $this->fail('Phiên đăng ký đã hết hạn. Vui lòng đăng ký lại.');
        }
        return $this->send_otp('pending_reg', $pending['data']['email'], $pending['data']['full_name'], 'đăng ký tài khoản', $pending['data']);
    }

    public function finish_registration($otp) {
        $result = $this->check_otp('pending_reg', $otp);
        if (!$result['ok']) {
            return $result;
        }
        $data = $result['data'];
        // Trong lúc chờ OTP, người khác có thể đã đăng ký trùng
        if ($taken = $this->already_taken($data['email'], $data['username'])) {
            return $this->fail($taken);
        }
        if (!$this->CI->Auth_model->create_user($data)) {
            return $this->fail('Không tạo được tài khoản. Vui lòng thử lại.');
        }
        return ['ok' => TRUE, 'message' => 'Đăng ký thành công! Hãy đăng nhập.'];
    }

    private function already_taken($email, $username) {
        if ($this->CI->Auth_model->get_user_by_email($email)) {
            return 'Email này đã được đăng ký!';
        }
        if ($this->CI->Auth_model->get_user_by_username($username)) {
            return 'Tên đăng nhập đã tồn tại!';
        }
        return NULL;
    }

    // =========================================================
    // QUÊN MẬT KHẨU
    // =========================================================

    /** Luôn trả lời giống nhau dù email có tài khoản hay không, để không lộ ai đang dùng web. */
    public function start_password_reset($email) {
        $email = is_string($email) ? strtolower(trim($email)) : '';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->fail('Email không hợp lệ!');
        }
        $this->CI->session->unset_userdata(['forgot_pass', 'reset_pass_allowed']);
        $user = $this->CI->Auth_model->get_user_by_email($email);

        if ($user && empty($user['is_banned'])) {
            $sent = $this->send_otp('forgot_pass', $email, $user['full_name'], 'đặt lại mật khẩu', ['user_id' => $user['id']]);
            if (!$sent['ok'] && ENVIRONMENT === 'development') {
                return $sent; // trên máy mình thì báo lỗi SMTP cho dễ sửa
            }
        } elseif (!$this->CI->rate_limiter->allow('otp_mail_ip', $this->CI->input->ip_address(), 20, 3600)) {
            return $this->fail('Bạn yêu cầu quá nhiều lần. Vui lòng thử lại sau 1 giờ.');
        }
        if (!$this->CI->session->userdata('forgot_pass')) {
            $this->CI->session->set_userdata('forgot_pass', $this->new_otp_record(['user_id' => 0]));
        }
        return ['ok' => TRUE, 'message' => 'Nếu email này có tài khoản, mã OTP đã được gửi đến hộp thư. Mã có hiệu lực 5 phút.'];
    }

    public function check_reset_otp($otp) {
        $result = $this->check_otp('forgot_pass', $otp);
        if ($result['ok']) {
            if (!$result['data']['user_id']) {
                return $this->fail('Mã OTP không chính xác!');
            }
            // Giấy phép đặt lại mật khẩu cũng chỉ sống 10 phút và chỉ dùng một lần
            $this->CI->session->set_userdata('reset_pass_allowed', [
                'user_id' => $result['data']['user_id'], 'expires' => time() + 600,
            ]);
        }
        return $result;
    }

    public function can_reset_password() {
        $permit = $this->CI->session->userdata('reset_pass_allowed');
        return is_array($permit) && time() <= $permit['expires'] ? (int) $permit['user_id'] : 0;
    }

    public function finish_password_reset($password, $confirm) {
        $user_id = $this->can_reset_password();
        if (!$user_id) {
            return $this->fail('Phiên đặt lại mật khẩu đã hết hạn. Vui lòng làm lại từ đầu.');
        }
        if ($password !== $confirm) {
            return $this->fail('Mật khẩu xác nhận không khớp!');
        }
        if ($problem = password_problem($password)) {
            return $this->fail($problem);
        }
        $this->CI->Auth_model->update_user($user_id, ['password' => password_hash($password, PASSWORD_DEFAULT)]);
        $this->CI->session->unset_userdata(['forgot_pass', 'reset_pass_allowed']);
        return ['ok' => TRUE, 'message' => 'Mật khẩu đã được thay đổi thành công! Vui lòng đăng nhập.'];
    }

    // =========================================================
    // OTP DÙNG CHUNG
    // =========================================================

    private function new_otp_record(array $data) {
        return [
            'otp'      => (string) random_int(100000, 999999),
            'expires'  => time() + self::OTP_LIFETIME,
            'sent_at'  => time(),
            'attempts' => 0,
            'data'     => $data,
        ];
    }

    private function send_otp($session_key, $email, $full_name, $purpose, array $data) {
        $previous = $this->CI->session->userdata($session_key);
        if ($previous && time() - $previous['sent_at'] < self::RESEND_COOLDOWN && $previous['data'] == $data) {
            return $this->fail('Vui lòng đợi ít nhất 1 phút rồi hãy yêu cầu mã mới.');
        }
        // Chặn dùng web này để dội bom email vào hộp thư người khác
        $limiter = $this->CI->rate_limiter;
        if (!$limiter->allow('otp_mail', $email, 5, 3600)
            || !$limiter->allow('otp_mail_ip', $this->CI->input->ip_address(), 20, 3600)) {
            return $this->fail('Bạn yêu cầu quá nhiều mã. Vui lòng thử lại sau 1 giờ.');
        }

        $record = $this->new_otp_record($data);
        $this->CI->load->library('email');
        $this->CI->email->clear();
        $this->CI->email->from(env_value('SMTP_USER', 'no-reply@hcmue.edu.vn'), 'HCMUE BookSwap');
        $this->CI->email->to($email);
        $this->CI->email->subject('[HCMUE BookSwap] Mã OTP ' . $purpose);
        $this->CI->email->message($this->CI->load->view('emails/otp', [
            'full_name' => $full_name,
            'otp'       => $record['otp'],
            'intro'     => 'Bạn vừa yêu cầu ' . $purpose . ' trên HCMUE BookSwap. Dưới đây là mã OTP để xác thực:',
        ], TRUE));

        if (!$this->CI->email->send()) {
            log_message('error', 'Không gửi được email OTP. Kiểm tra SMTP_USER và SMTP_PASS trong file .env.');
            return $this->fail('Không gửi được email lúc này. Vui lòng thử lại sau.');
        }
        $this->CI->session->set_userdata($session_key, $record);
        return ['ok' => TRUE, 'message' => 'Đã gửi mã OTP đến email của bạn!'];
    }

    private function check_otp($session_key, $input) {
        $record = $this->CI->session->userdata($session_key);
        if (!$record) {
            return $this->fail('Mã OTP không còn hiệu lực. Vui lòng yêu cầu mã mới.', TRUE);
        }
        if (time() > $record['expires'] || $record['attempts'] >= self::OTP_MAX_ATTEMPTS) {
            $this->CI->session->unset_userdata($session_key);
            return $this->fail('Mã OTP đã hết hạn hoặc bị nhập sai quá nhiều lần. Vui lòng yêu cầu mã mới.', TRUE);
        }
        if (!is_string($input) || !hash_equals($record['otp'], trim($input))) {
            $record['attempts']++;
            $this->CI->session->set_userdata($session_key, $record);
            return $this->fail('Mã OTP không chính xác! Bạn còn ' . (self::OTP_MAX_ATTEMPTS - $record['attempts']) . ' lần thử.');
        }
        $this->CI->session->unset_userdata($session_key);
        return ['ok' => TRUE, 'message' => 'OK', 'data' => $record['data']];
    }

    private function fail($message, $expired = FALSE) {
        return ['ok' => FALSE, 'message' => $message, 'expired' => $expired];
    }
}

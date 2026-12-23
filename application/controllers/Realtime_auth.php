<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Pusher gọi vào đây để hỏi: "người đang đăng nhập có được nghe kênh này không?"
 * Chỉ ký cho đúng kênh của chính người đó.
 *
 * @property Realtime $realtime
 */
class Realtime_auth extends MY_Controller {

    protected $post_only = ['index'];

    public function index() {
        $this->load->library('realtime');
        $socket_id = (string) $this->input->post('socket_id');
        $channel   = (string) $this->input->post('channel_name');
        $my_id     = (int) $this->session->userdata('user_id');

        if (!$my_id || !$this->realtime->is_configured()
            || $channel !== Realtime::channel($my_id)
            || !preg_match('/^\d+\.\d+$/', $socket_id)) {
            $this->json(['error' => 'Forbidden'], 403);
            return;
        }
        $this->json(['auth' => $this->realtime->sign($socket_id, $channel)]);
    }
}

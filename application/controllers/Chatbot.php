<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class Chatbot extends MY_Controller {

    protected $post_only = ['ask'];

    public function __construct() {
        parent::__construct();
        // Load model
        $this->load->model('Chatbot_model');
    }

    public function ask() {
        // Chỉ nhận AJAX request
        if (!$this->input->is_ajax_request()) {
            show_404();
        }

        $message = trim((string) $this->input->post('message'));

        if ($message === '' || mb_strlen($message, 'UTF-8') > 500) {
            $this->json(['status' => 'error', 'message' => 'Câu hỏi phải từ 1 đến 500 ký tự.']);
            return;
        }

        // Mỗi câu hỏi tốn hạn mức Gemini, nên giới hạn theo tài khoản (hoặc theo IP với khách)
        $this->load->library('rate_limiter');
        $user_id = $this->session->userdata('user_id');
        $who     = $user_id ? 'user:' . $user_id : 'ip:' . $this->input->ip_address();
        if (!$this->rate_limiter->allow('chatbot', $who, $user_id ? 20 : 10, 600)) {
            $this->json(['status' => 'error', 'message' => 'Bạn hỏi hơi nhanh. Vui lòng đợi vài phút rồi hỏi tiếp nhé.']);
            return;
        }

        // Gọi model xử lý câu hỏi với Gemini API
        $response = $this->Chatbot_model->ask($message);

        if (isset($response['error'])) {
            $this->json(['status' => 'error', 'message' => $response['error']]);
        } else {
            $this->json(['status' => 'success', 'reply' => $response['reply']]);
        }
    }
}

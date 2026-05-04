<?php
if (!defined('ABSPATH')) exit;

class IPPanel_Simple_SMS {
    
    private $api_key;
    private $sender;
    private $pattern_code;
    private $pattern_var;
    private $base_url = 'https://rest.ippanel.com/v1';
    
    public function __construct($api_key, $sender, $pattern_code = '', $pattern_var = 'code') {
        $this->api_key = $api_key;
        $this->sender = $sender;
        $this->pattern_code = $pattern_code;
        $this->pattern_var = $pattern_var;
    }
    
    public function send_otp($mobile, $otp_code, $site_name = 'وبسایت شما') {
        
        $mobile = preg_replace('/[^0-9]/', '', $mobile);
        if (substr($mobile, 0, 2) === '09') {
            $mobile = '98' . substr($mobile, 1);
        }
        
        // اگر پترن داریم، با پترن ارسال کن
        if (!empty($this->pattern_code)) {
            $url = $this->base_url . '/messages/patterns/send';
            
            $body = [
                'pattern_code' => $this->pattern_code,
                'originator' => $this->sender,
                'recipient' => $mobile,
                'values' => [
                    $this->pattern_var => (string)$otp_code
                ]
            ];
            
            $response = wp_remote_post($url, [
                'headers' => [
                    'Authorization' => 'AccessKey ' . $this->api_key,
                    'Content-Type' => 'application/json'
                ],
                'body' => json_encode($body),
                'timeout' => 30
            ]);
        } else {
            // اگر پترن نداشتیم، روش عادی
            $url = $this->base_url . '/messages';
            $message = "کد تایید $site_name : $otp_code";
            
            $body = [
                'originator' => $this->sender,
                'message' => $message,
                'recipients' => [$mobile]
            ];
            
            $response = wp_remote_post($url, [
                'headers' => [
                    'Authorization' => 'AccessKey ' . $this->api_key,
                    'Content-Type' => 'application/json'
                ],
                'body' => json_encode($body),
                'timeout' => 30
            ]);
        }
        
        if (is_wp_error($response)) {
            return ['success' => false, 'error' => $response->get_error_message()];
        }
        
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);
        
        if (isset($data['data']['bulk_id'])) {
            return ['success' => true, 'tracking_code' => $data['data']['bulk_id']];
        } else {
            return ['success' => false, 'error' => $data['message'] ?? 'خطای ناشناخته'];
        }
    }
}
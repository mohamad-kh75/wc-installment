<?php
if (!defined('ABSPATH')) exit;

class Jibit_API {

    private $api_key;
    private $secret_key;
    private $base_url = 'https://napi.jibit.ir/ide';

    public function __construct($api_key, $secret_key) {
        $this->api_key = $api_key;
        $this->secret_key = $secret_key;
    }

    /* ===============================
       TOKEN MANAGEMENT
    =============================== */

    private function get_saved_token() {

        $token_data = get_option('jibit_token_data');

        if (!$token_data) return false;

        if (time() >= $token_data['expires_at']) {
            return $this->refresh_token($token_data['refreshToken']);
        }

        return $token_data['accessToken'];
    }

    private function save_token($data) {

        $token_data = [
            'accessToken'  => $data['accessToken'],
            'refreshToken' => $data['refreshToken'],
            'expires_at'   => time() + (23 * 60 * 60)
        ];

        update_option('jibit_token_data', $token_data);

        return $data['accessToken'];
    }

    public function generate_token() {

        $response = wp_remote_post($this->base_url . '/v1/tokens/generate', [
            'headers' => [
                'Content-Type' => 'application/json'
            ],
            'body' => json_encode([
                'apiKey'    => $this->api_key,
                'secretKey' => $this->secret_key
            ])
        ]);

        if (is_wp_error($response)) return false;

        $body = json_decode(wp_remote_retrieve_body($response), true);

        if (!empty($body['accessToken'])) {
            return $this->save_token($body);
        }

        return false;
    }

    private function refresh_token($refresh_token) {

        $response = wp_remote_post($this->base_url . '/v1/tokens/refresh', [
            'headers' => [
                'Content-Type' => 'application/json'
            ],
            'body' => json_encode([
                'accessToken'  => '',
                'refreshToken' => $refresh_token
            ])
        ]);

        if (is_wp_error($response)) return false;

        $body = json_decode(wp_remote_retrieve_body($response), true);

        if (!empty($body['accessToken'])) {
            return $this->save_token($body);
        }

        return false;
    }

    private function get_access_token() {

        $token = $this->get_saved_token();

        if ($token) return $token;

        return $this->generate_token();
    }

    /* ===============================
       MATCHING SERVICE
    =============================== */

    public function verify_national_mobile($national_code, $mobile) {

        $token = $this->get_access_token();

        if (!$token) {
            return ['success' => false];
        }

        $url = add_query_arg([
            'nationalCode' => $national_code,
            'mobileNumber' => $mobile
        ], $this->base_url . '/v1/services/matching');

        $response = wp_remote_get($url, [
            'headers' => [
                'Authorization' => 'Bearer ' . $token
            ]
        ]);

        if (is_wp_error($response)) {
            return ['success' => false];
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        
        
        if (isset($body['matched']) && $body['matched'] === true) {
            return [
                'success' => true,
                'matched' => true
            ];
        }

        return [
            'success' => true,
            'matched' => false
        ];
    }
}

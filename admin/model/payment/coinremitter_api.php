<?php

namespace Opencart\Admin\Model\Extension\Coinremitter\Payment;

define('CR_BASE_URL', 'https://api.coinremitter.com/');
class CoinremitterApi extends \Opencart\System\Engine\Model
{
    private static $instance;

    public $ciphering = "AES-256-CBC"; // Store the legacy cipher method
    public $options = 0; //a bitwise disjunction of the flags OPENSSL_RAW_DATA and OPENSSL_ZERO_PADDING.
    public $encryption_iv = 'Coinremitter__iv'; // Non-NULL (precisely 16 bytes) Initialization Vector for legacy migration

    /**
     * @param  object  $registry  Registry Object
     */
    public static function get_instance($registry)
    {
        if (is_null(static::$instance)) {
            static::$instance = new static($registry);
        }

        return static::$instance;
    }

    /**
     * @param  string  $endPoint   api end point
     * @param  array  $postdata  Key-value pair
     * @param  bool $is_get  TRUE/FALSE 
     */

    public function apiCall($endPoint = '', $postdata = array())
    {

        $api_url = CR_BASE_URL;
        $api_version = 'v1';
        $plugin_version = '0.0.9';
        $url = $api_url . $api_version . $endPoint;

        $opencart_version = '';
        if (VERSION) {
            $opencart_version = VERSION;
        }
        $user_agent = 'Opencart@' . $opencart_version . ' crplugin@'. $plugin_version;

        $header = array(
            "Content-Type: application/json",
            "User-Agent: " . $user_agent
        );

        if (isset($postdata['password'])) {
            $header[] = "X-Api-Password: " . $this->decrypt($postdata['password'], true);
        }
        if (isset($postdata['api_key'])) {
            $header[] = "X-Api-Key: " . $postdata['api_key'];
        }

        unset($postdata['password']);
        unset($postdata['api_key']);

        $options = [
            'http' => [
                'header' => $header,
                'ignore_errors' =>  true,
                'method'  => 'POST', //We are using the POST HTTP method.
                'content' => json_encode($postdata)
            ],
        ];

        
        $streamContext  = stream_context_create($options);
        $result = @file_get_contents($url, FALSE, $streamContext);
        if ($result === false) {
            return array('success' => false, 'error' => "server_error", "error_code" => 1002, 'msg' => 'Something went wrong. Please try again later.');
        }
        return json_decode($result, true);
    }

    public function get_encryption_key()
    {
        $key = '';
        try {
            $key = (string)$this->config->get('config_encryption');
        } catch (\Throwable $e) {}

        if ($key === '') {
            try {
                $key = (string)$this->config->get('coinremitter_encryption_key');
            } catch (\Throwable $e) {}
        }

        if ($key === '' && isset($this->db)) {
            try {
                $query = $this->db->query("SELECT `value` FROM `" . DB_PREFIX . "setting` WHERE `store_id` = '0' AND `code` = 'coinremitter_security' AND `key` = 'coinremitter_encryption_key' LIMIT 1");
                if ($query && $query->num_rows && !empty($query->row['value'])) {
                    $key = (string)$query->row['value'];
                } else {
                    $key = bin2hex(random_bytes(32));
                    $this->db->query("INSERT INTO `" . DB_PREFIX . "setting` SET `store_id` = '0', `code` = 'coinremitter_security', `key` = 'coinremitter_encryption_key', `value` = '" . $this->db->escape($key) . "', `serialized` = '0'");
                }
                if (isset($this->config)) {
                    $this->config->set('coinremitter_encryption_key', $key);
                }
            } catch (\Throwable $e) {}
        }

        if ($key === '') {
            throw new \RuntimeException('Coinremitter encryption key is not configured.');
        }

        return hash('sha256', $key, true);
    }

    public function encrypt($value)
    {
        if (!$value) {
            return false;
        }

        $key = $this->get_encryption_key();
        $iv_length = openssl_cipher_iv_length('aes-256-gcm');
        $iv = function_exists('random_bytes') ? random_bytes($iv_length) : openssl_random_pseudo_bytes($iv_length);
        $tag = '';
        $encrypted = openssl_encrypt((string)$value, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);

        if ($encrypted === false || strlen($tag) !== 16) {
            return false;
        }

        return 'crv3:' . base64_encode($iv . $tag . $encrypted);
    }

    public function decrypt($value, bool $allowLegacy = false)
    {
        if (!$value) {
            return false;
        }

        // Handle URL-encoded prefix or percent-encoding
        if (strpos($value, '%') !== false) {
            $value = rawurldecode($value);
        }

        // Authenticated AES-256-GCM format
        if (strpos($value, 'crv3:') === 0) {
            $raw = base64_decode(substr($value, 5), true);
            $iv_length = openssl_cipher_iv_length('aes-256-gcm');
            $tag_length = 16;
            if ($raw === false || strlen($raw) <= ($iv_length + $tag_length)) {
                return false;
            }

            $iv = substr($raw, 0, $iv_length);
            $tag = substr($raw, $iv_length, $tag_length);
            $ciphertext = substr($raw, $iv_length + $tag_length);
            $key = $this->get_encryption_key();

            $decrypted = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            return ($decrypted === false) ? false : $decrypted;
        }

        // Legacy AES-256-CBC format (only permitted for un-migrated wallet passwords)
        if ($allowLegacy && strpos($value, 'crv2:') === 0) {
            $raw = base64_decode(substr($value, 5), true);
            if ($raw === false || strlen($raw) <= 16) {
                return false;
            }

            $iv = substr($raw, 0, 16);
            $ciphertext = substr($raw, 16);
            $key = $this->get_encryption_key();

            $decrypted = openssl_decrypt($ciphertext, $this->ciphering, $key, OPENSSL_RAW_DATA, $iv);
            return ($decrypted === false) ? false : $decrypted;
        }

        return false;
    }
}

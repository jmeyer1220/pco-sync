<?php
namespace ArtSpeak\PcoSync\Auth;

if (!defined('ABSPATH')) exit;

// Authenticated encryption at rest for OAuth tokens, keyed from wp_salt('auth').
// Uses libsodium XChaCha20-Poly1305 when available, else OpenSSL AES-256-GCM.
final class Crypto {
  const PREFIX_SODIUM = 's1:';
  const PREFIX_OPENSSL = 'o1:';
  const OPENSSL_CIPHER = 'aes-256-gcm';

  private $salt;
  private $prefer_sodium;

  public function __construct(?string $salt = null, bool $prefer_sodium = true) {
    $this->salt = $salt;
    $this->prefer_sodium = $prefer_sodium;
  }

  public function encrypt(array $payload): string {
    $plaintext = wp_json_encode($payload);
    if (!is_string($plaintext)) {
      throw new \RuntimeException('Could not encode token payload.');
    }
    $key = $this->key();

    if ($this->prefer_sodium && function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')) {
      $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
      $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, '', $nonce, $key);
      return self::PREFIX_SODIUM . base64_encode($nonce . $cipher);
    }

    if (function_exists('openssl_encrypt')) {
      $iv_len = openssl_cipher_iv_length(self::OPENSSL_CIPHER);
      $iv = random_bytes($iv_len > 0 ? $iv_len : 12);
      $tag = '';
      $cipher = openssl_encrypt($plaintext, self::OPENSSL_CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
      if ($cipher === false || strlen($tag) !== 16) {
        throw new \RuntimeException('OpenSSL token encryption failed.');
      }
      return self::PREFIX_OPENSSL . base64_encode($iv . $tag . $cipher);
    }

    throw new \RuntimeException('No supported AEAD cipher available (sodium or openssl required).');
  }

  public function decrypt(string $blob): ?array {
    $key = $this->key();
    $plaintext = null;

    if (strncmp($blob, self::PREFIX_SODIUM, strlen(self::PREFIX_SODIUM)) === 0) {
      if (!function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_decrypt')) {
        return null;
      }
      $raw = base64_decode(substr($blob, strlen(self::PREFIX_SODIUM)), true);
      $nonce_len = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
      $min_len = $nonce_len + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;
      if ($raw === false || strlen($raw) < $min_len) {
        return null;
      }
      $nonce = substr($raw, 0, $nonce_len);
      $cipher = substr($raw, $nonce_len);
      try {
        $opened = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($cipher, '', $nonce, $key);
      } catch (\Throwable $e) {
        return null;
      }
      if ($opened === false) {
        return null;
      }
      $plaintext = $opened;
    } elseif (strncmp($blob, self::PREFIX_OPENSSL, strlen(self::PREFIX_OPENSSL)) === 0) {
      if (!function_exists('openssl_decrypt')) {
        return null;
      }
      $raw = base64_decode(substr($blob, strlen(self::PREFIX_OPENSSL)), true);
      $iv_len = openssl_cipher_iv_length(self::OPENSSL_CIPHER);
      $iv_len = $iv_len > 0 ? $iv_len : 12;
      if ($raw === false || strlen($raw) < $iv_len + 16) {
        return null;
      }
      $iv = substr($raw, 0, $iv_len);
      $tag = substr($raw, $iv_len, 16);
      $cipher = substr($raw, $iv_len + 16);
      $opened = openssl_decrypt($cipher, self::OPENSSL_CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '');
      if ($opened === false) {
        return null;
      }
      $plaintext = $opened;
    } else {
      return null;
    }

    $decoded = json_decode($plaintext, true);
    return is_array($decoded) ? $decoded : null;
  }

  private function key(): string {
    $salt = $this->salt;
    if ($salt === null) {
      if (function_exists('wp_salt')) {
        $salt = (string) wp_salt('auth');
      } elseif (defined('AUTH_KEY')) {
        $salt = (string) AUTH_KEY;
      } else {
        $salt = 'pco-sync-unit-fallback';
      }
    }
    return hash('sha256', 'pco-sync-oauth-v1|' . $salt, true);
  }
}

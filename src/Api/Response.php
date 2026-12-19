<?php
namespace ArtSpeak\PcoSync\Api;

if (!defined('ABSPATH')) exit;

// One Planning Center reply. $error is set for transport failures (WP_Error); $code is the HTTP status otherwise.
final class Response {
  public $code;
  public $data;
  public $error;

  public function __construct(int $code, ?array $data, ?string $error = null) {
    $this->code = $code;
    $this->data = $data;
    $this->error = $error;
  }

  public function is_transport_error(): bool {
    return $this->error !== null;
  }

  public function ok(): bool {
    return $this->error === null && $this->code >= 200 && $this->code < 300;
  }

  // The JSON:API "data" list, or [] when absent.
  public function items(): array {
    return (is_array($this->data) && isset($this->data['data']) && is_array($this->data['data'])) ? $this->data['data'] : [];
  }
}

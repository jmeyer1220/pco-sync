<?php
namespace ArtSpeak\PcoSync\Auth;

use ArtSpeak\PcoSync\Settings;

if (!defined('ABSPATH')) exit;

// Personal Access Token authentication (HTTP Basic auth from Settings or wp-config.php constants).
final class PatProvider implements Provider {
  private $settings;

  public function __construct(Settings $settings) {
    $this->settings = $settings;
  }

  public function authorization_header(): ?string {
    if (!$this->is_connected()) {
      return null;
    }
    return 'Basic ' . base64_encode($this->settings->app_id() . ':' . $this->settings->app_secret());
  }

  public function mode(): string {
    return 'pat';
  }

  public function is_connected(): bool {
    return $this->settings->app_id() !== '' && $this->settings->app_secret() !== '';
  }

  public function status(): array {
    $connected = $this->is_connected();
    return [
      'mode' => 'pat',
      'connected' => $connected,
      'status' => $connected ? 'ok' : 'disconnected',
      'from_constants' => $this->settings->from_constants(),
      'error_message' => $connected ? '' : 'Missing Personal Access Token credentials.',
    ];
  }

  public function refresh_on_unauthorized(): bool {
    return false;
  }
}

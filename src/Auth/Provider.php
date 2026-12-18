<?php
namespace ArtSpeak\PcoSync\Auth;

if (!defined('ABSPATH')) exit;

// Authentication provider for Planning Center API requests (PAT Basic auth or OAuth Bearer).
interface Provider {
  // Returns the Authorization header value ("Basic ..." or "Bearer ..."), or null when unavailable.
  public function authorization_header(): ?string;

  // 'pat' or 'oauth'.
  public function mode(): string;

  // True when usable credentials exist for this mode.
  public function is_connected(): bool;

  // Non-secret health summary for admin screens, CLI and error messages.
  public function status(): array;

  // Called once by Api\Client on HTTP 401. Returns true when a fresh credential is ready for retry.
  public function refresh_on_unauthorized(): bool;
}

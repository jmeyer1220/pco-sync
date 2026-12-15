<?php
namespace ArtSpeak\PcoSync;

use ArtSpeak\PcoSync\Admin\SettingsPage;
use ArtSpeak\PcoSync\Api\Client;
use ArtSpeak\PcoSync\Store\Cleanup;
use ArtSpeak\PcoSync\Store\Upserter;
use ArtSpeak\PcoSync\Sync\Importer;
use ArtSpeak\PcoSync\Taxonomy\Tags;
use ArtSpeak\PcoSync\Webhook\Controller;

if (!defined('ABSPATH')) exit;

// Builds the services once and wires the WordPress hooks. Hook names are the 1.x ones.
final class Plugin {
  public $settings;
  public $client;
  public $upserter;
  public $tags;
  public $importer;
  public $cleanup;
  public $webhook;
  public $admin;

  public function __construct() {
    $this->settings = new Settings();
    $this->client = new Client($this->settings);
    $this->upserter = new Upserter($this->settings);
    $this->tags = new Tags($this->settings, $this->client);
    $this->importer = new Importer($this->settings, $this->client, $this->upserter, $this->tags);
    $this->cleanup = new Cleanup($this->settings, $this->client);
    $this->webhook = new Controller(
      $this->settings,
      function ($kind, $item) {
        $kind === 'groups' ? $this->importer->process_group($item) : $this->importer->process_event($item);
      },
      function ($kind, $id) {
        $this->upserter->trash_for_source($kind, $id);
      }
    );
    $this->admin = new SettingsPage($this->settings, [
      'planning_center_create_taxonomies' => function () {
        $this->tags->pull('groups');
        $this->tags->pull('calendar');
      },
      'planning_center_manual_import' => [$this->importer, 'queue_all'],
      'planning_center_manual_tag_assignment' => function () {
        $this->tags->assign_tags_to_groups();
        $this->tags->assign_tags_to_events();
      },
      'planning_center_manual_tag_import' => function () {},
      'planning_center_manual_event_import' => [$this->importer, 'queue_events'],
    ]);
  }

  public function register_post_types(): void {
    foreach (['events' => 'Events', 'groups' => 'Groups'] as $type => $label) {
      if ($this->settings->post_type_for($type) === $type && !post_type_exists($type)) {
        register_post_type($type, [
          'label' => $label,
          'public' => true,
          'supports' => ['title', 'editor', 'thumbnail'],
          'has_archive' => true,
          'rewrite' => ['slug' => $type],
        ]);
      }
    }
  }
}

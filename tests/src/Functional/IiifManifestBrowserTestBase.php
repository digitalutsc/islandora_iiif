<?php

namespace Drupal\Tests\islandora_iiif\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\islandora_iiif\Traits\IiifManifestTestTrait;

/**
 * Base class for the browser tests: the Islandora Lite model and views.
 */
abstract class IiifManifestBrowserTestBase extends BrowserTestBase {

  use IiifManifestTestTrait;

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected $profile = 'minimal';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'field',
    'file',
    'image',
    'link',
    'text',
    'filter',
    'taxonomy',
    'node',
    'media',
    'views',
    'serialization',
    'rest',
    'termwithuri_condition',
    'islandora_iiif',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpIslandoraModel();
    $this->setIiifSettings([
      'iiif_server' => 'https://iiif.example.org/iiif/2',
      'use_relative_paths' => FALSE,
      'show_title' => 'none',
    ]);
    // The views were saved in this process: give the site their routes.
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Fetches a manifest and decodes it.
   *
   * @param string $path
   *   The manifest path.
   *
   * @return array
   *   The decoded manifest.
   */
  protected function getManifest(string $path): array {
    $json = $this->drupalGet($path);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseHeaderContains('Content-Type', 'application/json');
    return json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR);
  }

}

<?php

namespace Drupal\Tests\islandora_iiif\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\islandora_iiif\Traits\IiifManifestTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\views\Views;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Base class for the manifest kernel tests.
 *
 * Renders the manifest views for a request to http://localhost, with the
 * HTTP client (used to fetch info.json from the IIIF server) answered by a
 * Guzzle mock handler.
 */
abstract class IiifManifestKernelTestBase extends KernelTestBase {

  use IiifManifestTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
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
    'islandora_iiif_test',
  ];

  /**
   * The responses the IIIF server gives, in order.
   *
   * @var \GuzzleHttp\Handler\MockHandler
   */
  protected MockHandler $iiifServer;

  /**
   * The requests made to the IIIF server.
   *
   * @var array
   */
  protected array $iiifRequests = [];

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem() {
    parent::setUpFilesystem();
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('node', ['node_access']);
    $this->installConfig([
      'field',
      'filter',
      'node',
      'media',
      'image',
      'system',
      'views',
      'islandora_iiif',
    ]);

    $this->setUpIslandoraModel();
    $this->setIiifSettings([
      'iiif_server' => 'https://iiif.example.org/iiif/2',
      'use_relative_paths' => FALSE,
      'show_title' => 'none',
    ]);

    // A visitor: sees published content and media, nothing else.
    $this->setUpCurrentUser(['uid' => 2], ['access content', 'view media']);

    $this->iiifServer = new MockHandler();
    $stack = HandlerStack::create($this->iiifServer);
    $stack->push(Middleware::history($this->iiifRequests));
    $this->container->set('http_client', new Client(['handler' => $stack]));
  }

  /**
   * Renders a manifest view display as the request for the given path.
   *
   * @param string $path
   *   The requested path, e.g. "/node/1/book-manifest".
   * @param string $view_id
   *   The view.
   * @param string $display_id
   *   The display.
   * @param array $args
   *   The view arguments (the IDs in the path).
   *
   * @return string
   *   The manifest as returned by the style plugin.
   */
  protected function renderManifestJson(string $path, string $view_id, string $display_id, array $args): string {
    $request = Request::create('http://localhost' . $path);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);

    // A warning or notice while the manifest is built fails the test, as it
    // does for a page request in a browser test.
    set_error_handler(function (int $errno, string $message, string $file, int $line): bool {
      if (!(error_reporting() & $errno)) {
        return FALSE;
      }
      throw new \ErrorException($message, 0, $errno, $file, $line);
    }, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE);
    try {
      $view = Views::getView($view_id);
      $this->assertTrue($view->setDisplay($display_id));
      $view->setArguments($args);
      $view->execute();
      return (string) $view->style_plugin->render();
    }
    finally {
      restore_error_handler();
      $this->container->get('request_stack')->pop();
    }
  }

  /**
   * Renders a manifest and decodes it.
   *
   * @param string $path
   *   The requested path.
   * @param string $view_id
   *   The view.
   * @param string $display_id
   *   The display.
   * @param array $args
   *   The view arguments.
   *
   * @return array
   *   The decoded manifest.
   */
  protected function renderManifest(string $path, string $view_id, string $display_id, array $args): array {
    $json = $this->renderManifestJson($path, $view_id, $display_id, $args);
    return json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * Renders the book manifest of a node.
   *
   * @param int|string $nid
   *   The book node ID.
   *
   * @return array
   *   The decoded manifest.
   */
  protected function bookManifest($nid): array {
    return $this->renderManifest("/node/$nid/book-manifest", 'iiif_manifest', 'rest_export_1', [$nid]);
  }

  /**
   * Returns the canvases of a manifest.
   *
   * @param array $manifest
   *   The decoded manifest.
   *
   * @return array
   *   The canvases, or an empty array.
   */
  protected function canvases(array $manifest): array {
    return $manifest['sequences'][0]['canvases'] ?? [];
  }

}

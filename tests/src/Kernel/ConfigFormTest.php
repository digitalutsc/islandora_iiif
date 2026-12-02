<?php

namespace Drupal\Tests\islandora_iiif\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\islandora_iiif\Form\IslandoraIIIFConfigForm;
use Drupal\KernelTests\KernelTestBase;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the IIIF settings form (admin/config/iiif) and its config.
 *
 * The form checks that the IIIF server answers a HEAD request; the HTTP
 * client is answered by a Guzzle mock handler.
 *
 * @group islandora_iiif
 */
#[RunTestsInSeparateProcesses]
class ConfigFormTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'taxonomy',
    'termwithuri_condition',
    'islandora_iiif',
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
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['islandora_iiif']);

    $this->iiifServer = new MockHandler();
    $stack = HandlerStack::create($this->iiifServer);
    $stack->push(Middleware::history($this->iiifRequests));
    $this->container->set('http_client', new Client(['handler' => $stack]));
  }

  /**
   * Submits the settings form.
   *
   * @param array $values
   *   The submitted values.
   *
   * @return string[]
   *   The validation errors.
   */
  protected function submitSettings(array $values): array {
    $form_state = (new FormState())->setValues($values + [
      // An unchecked checkbox, as a programmed submission gives it.
      'use_relative_paths' => NULL,
      'show_title' => 'none',
    ]);
    \Drupal::formBuilder()->submitForm(IslandoraIIIFConfigForm::class, $form_state);
    return array_map('strval', $form_state->getErrors());
  }

  /**
   * The installed config is empty and valid.
   */
  public function testInstalledConfig(): void {
    $config = $this->config('islandora_iiif.settings');
    $this->assertNull($config->get('iiif_server'));
    $this->assertNull($config->get('use_relative_paths'));
    $this->assertNull($config->get('show_title'));
  }

  /**
   * A server that answers 200 is saved, with the other settings.
   */
  public function testSaveReachableServer(): void {
    $this->iiifServer->append(new Response(200));
    $errors = $this->submitSettings([
      'iiif_server' => 'https://iiif.example.org/iiif/2',
      'use_relative_paths' => 1,
      'show_title' => 'node',
    ]);
    $this->assertSame([], $errors);

    $this->assertCount(1, $this->iiifRequests);
    $this->assertSame('HEAD', $this->iiifRequests[0]['request']->getMethod());
    $this->assertSame('https://iiif.example.org/iiif/2', (string) $this->iiifRequests[0]['request']->getUri());

    $config = $this->config('islandora_iiif.settings');
    $this->assertSame('https://iiif.example.org/iiif/2', $config->get('iiif_server'));
    // Stored as the schema's boolean, not the checkbox's integer.
    $this->assertTrue($config->get('use_relative_paths'));
    $this->assertSame('node', $config->get('show_title'));
  }

  /**
   * An empty server is saved without asking anything.
   */
  public function testSaveEmptyServer(): void {
    $errors = $this->submitSettings(['iiif_server' => '', 'show_title' => 'view']);
    $this->assertSame([], $errors);
    $this->assertSame([], $this->iiifRequests);
    $this->assertSame('view', $this->config('islandora_iiif.settings')->get('show_title'));
    $this->assertFalse($this->config('islandora_iiif.settings')->get('use_relative_paths'));
  }

  /**
   * A server that doesn't answer 200 is refused, and nothing is saved.
   */
  public function testUnreachableServer(): void {
    $server = 'https://iiif.example.org/iiif/2';
    $this->iiifServer->append(
      new Response(404),
      new Response(500),
      new Response(503),
      new ConnectException('Could not resolve host', new PsrRequest('HEAD', $server)),
      new Response(204),
    );
    foreach (['404', '500', '503', 'connect', '204'] as $case) {
      $errors = $this->submitSettings(['iiif_server' => $server]);
      $this->assertSame(['iiif_server' => 'IIIF Server does not seem to be accessible.'], $errors, $case);
    }
    $this->assertNull($this->config('islandora_iiif.settings')->get('iiif_server'));
  }

  /**
   * An address that is not a URL is refused without a request.
   */
  public function testInvalidUrl(): void {
    $errors = $this->submitSettings(['iiif_server' => 'not a url']);
    $this->assertArrayHasKey('iiif_server', $errors);
    $this->assertSame([], $this->iiifRequests);
    $this->assertNull($this->config('islandora_iiif.settings')->get('iiif_server'));
  }

}

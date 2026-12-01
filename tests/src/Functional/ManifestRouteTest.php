<?php

namespace Drupal\Tests\islandora_iiif\Functional;

use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the manifest routes Mirador loads, over HTTP.
 *
 * @group islandora_iiif
 */
#[RunTestsInSeparateProcesses]
class ManifestRouteTest extends IiifManifestBrowserTestBase {

  /**
   * Creates an image file from one of core's test images.
   *
   * @param string $uri
   *   The file URI.
   *
   * @return \Drupal\file\FileInterface
   *   The file.
   */
  protected function createTestImage(string $uri) {
    $content = file_get_contents(\Drupal::root() . '/core/tests/fixtures/files/image-test.jpg');
    return $this->createFile($uri, 'image/jpeg', $content);
  }

  /**
   * The book manifest of a book with two pages, for anonymous visitors.
   */
  public function testBookManifestRoute(): void {
    $book = $this->createObject('Book of "Hours"');
    $pages = [];
    foreach ([2, 1] as $weight) {
      $image = $this->createImageMedia($this->createTestImage("public://book/page-$weight.jpg"), 'service', NULL, NULL);
      $pages[$weight] = $image;
      $this->createObject("Page $weight", [
        'field_part_of' => $book,
        'field_weight' => $weight,
        'field_islandora_object_media' => [$image],
      ]);
    }
    [$width, $height] = getimagesize(\Drupal::root() . '/core/tests/fixtures/files/image-test.jpg');

    $manifest = $this->getManifest('node/' . $book->id() . '/book-manifest');
    $this->assertSame('sc:Manifest', $manifest['@type']);
    $this->assertSame([['label' => 'Title', 'value' => 'Book of "Hours"']], $manifest['metadata']);
    // The request was http, the IDs are https (the sites are behind TLS).
    $base = preg_replace('#^http://#', 'https://', $this->baseUrl) . '/node/' . $book->id();
    $this->assertSame("$base/sequence/normal", $manifest['sequences'][0]['@id']);

    $canvases = $manifest['sequences'][0]['canvases'];
    $this->assertSame(['page-1.jpg', 'page-2.jpg'], array_column($canvases, 'label'));
    $this->assertSame("$base/canvas/" . $pages[1]->id(), $canvases[0]['@id']);
    // The size ImageItem read from the file.
    $this->assertSame([$width, $height], [$canvases[0]['width'], $canvases[0]['height']]);
    $file_url = $pages[1]->get('field_media_image')->entity->createFileUrl(FALSE);
    $this->assertSame('https://iiif.example.org/iiif/2/' . urlencode($file_url), $canvases[0]['images'][0]['resource']['service']['@id']);
    $this->assertStringEndsWith('/book/page-1.jpg', $file_url);
  }

  /**
   * The single item and media manifests.
   */
  public function testItemAndMediaManifestRoutes(): void {
    $image = $this->createImageMedia($this->createTestImage('public://photo.jpg'), 'service', NULL, NULL);
    $item = $this->createObject('Photograph', ['field_islandora_object_media' => [$image]]);

    $manifest = $this->getManifest('node/' . $item->id() . '/manifest');
    $this->assertCount(1, $manifest['sequences'][0]['canvases']);
    $this->assertSame('photo.jpg', $manifest['sequences'][0]['canvases'][0]['label']);

    $this->grantPermissions(Role::load(RoleInterface::ANONYMOUS_ID), ['view media']);
    $manifest = $this->getManifest('media/' . $image->id() . '/manifest');
    $this->assertCount(1, $manifest['sequences'][0]['canvases']);
    $this->assertSame('photo.jpg', $manifest['sequences'][0]['canvases'][0]['label']);
  }

  /**
   * Without an IIIF server the route answers an empty manifest.
   */
  public function testNoIiifServer(): void {
    $book = $this->createObject('Book');
    $image = $this->createImageMedia($this->createTestImage('public://page.jpg'));
    $this->createObject('Page', [
      'field_part_of' => $book,
      'field_weight' => 1,
      'field_islandora_object_media' => [$image],
    ]);
    $this->setIiifSettings(['iiif_server' => NULL]);
    $this->assertSame([], $this->getManifest('node/' . $book->id() . '/book-manifest'));
  }

  /**
   * Visitors without "access content" get a 403.
   */
  public function testAccessDenied(): void {
    $book = $this->createObject('Book');
    user_role_revoke_permissions(RoleInterface::ANONYMOUS_ID, ['access content']);
    $this->drupalGet('node/' . $book->id() . '/book-manifest');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * A TIFF tile in a file field gets its size from the file.
   *
   * When the IIIF server can't be reached, the size of a TIFF is read from
   * the file on disk; a missing file leaves it unknown.
   */
  public function testTiffSizeFromFile(): void {
    $view = View::load('iiif_manifest');
    $display = &$view->getDisplay('rest_export_1');
    $display['display_options']['style']['options']['iiif_tile_field']['field_media_file'] = 'field_media_file';
    $view->save();
    // A host that doesn't resolve.
    $this->setIiifSettings(['iiif_server' => 'http://iiif.invalid/iiif/2']);

    // A minimal little-endian TIFF: 300 x 500 pixels.
    $tiff = pack('a2vV', 'II', 42, 8) . pack('v', 2)
      . pack('vvVvv', 256, 3, 1, 300, 0)
      . pack('vvVvv', 257, 3, 1, 500, 0)
      . pack('V', 0);
    $book = $this->createObject('Book');
    $media = $this->createFileMedia($this->createFile('public://scan.tif', 'image/tiff', $tiff), 'service');
    $this->createObject('Page', [
      'field_part_of' => $book,
      'field_weight' => 1,
      'field_islandora_object_media' => [$media],
    ]);

    // A page whose TIFF is missing on disk.
    $missing = $this->createFileMedia($this->createFile('public://missing.tif', 'image/tiff'), 'service');
    $this->createObject('Page 2', [
      'field_part_of' => $book,
      'field_weight' => 2,
      'field_islandora_object_media' => [$missing],
    ]);

    $canvases = $this->getManifest('node/' . $book->id() . '/book-manifest')['sequences'][0]['canvases'];
    $this->assertSame(['scan.tif', 'missing.tif'], array_column($canvases, 'label'));
    $this->assertSame([300, 500], [$canvases[0]['width'], $canvases[0]['height']]);
    $this->assertSame([0, 0], [$canvases[1]['width'], $canvases[1]['height']]);
  }

}

<?php

namespace Drupal\Tests\islandora_iiif\Kernel;

use Drupal\views\Entity\View;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the canvas sizes of images whose size Drupal doesn't know.
 *
 * JP2 service files and TIFFs in file fields have no stored size: the size
 * comes from the IIIF server's info.json, or from the file itself.
 *
 * @group islandora_iiif
 */
#[RunTestsInSeparateProcesses]
class CanvasDimensionsTest extends IiifManifestKernelTestBase {

  /**
   * Creates a book whose one page has a JP2 service file of unknown size.
   *
   * @return array
   *   The book node ID and the IIIF service URL of the page image.
   */
  protected function createJp2Book(): array {
    $book = $this->createObject('Book');
    // GD can't read JP2, so the image field has no size, as on the sites.
    $file = $this->createFile('public://page-1.jp2', 'image/jp2', 'not a JP2');
    $media = $this->createImageMedia($file, 'service', NULL, NULL);
    $this->assertNull($media->get('field_media_image')->width);
    $this->createObject('Page 1', [
      'field_part_of' => $book,
      'field_weight' => 1,
      'field_islandora_object_media' => [$media],
    ]);
    $service = 'https://iiif.example.org/iiif/2/' . urlencode($file->createFileUrl(FALSE));
    return [$book->id(), $service];
  }

  /**
   * Returns the size of the only canvas of a book manifest.
   *
   * @param int|string $nid
   *   The book node ID.
   *
   * @return array
   *   The canvas width and height, then the image resource's.
   */
  protected function canvasSize($nid): array {
    $canvases = $this->canvases($this->bookManifest($nid));
    $this->assertCount(1, $canvases);
    $resource = $canvases[0]['images'][0]['resource'];
    return [
      $canvases[0]['width'],
      $canvases[0]['height'],
      $resource['width'],
      $resource['height'],
    ];
  }

  /**
   * The size is read from the IIIF server's info.json.
   */
  public function testSizeFromInfoJson(): void {
    [$nid, $service] = $this->createJp2Book();
    $this->iiifServer->append(new Response(200, ['Content-Type' => 'application/json'], json_encode([
      '@context' => 'http://iiif.io/api/image/2/context.json',
      '@id' => $service,
      'width' => 4000,
      'height' => 3000,
    ])));

    $this->assertSame([4000, 3000, 4000, 3000], $this->canvasSize($nid));
    $this->assertCount(1, $this->iiifRequests);
    $request = $this->iiifRequests[0]['request'];
    $this->assertSame('GET', $request->getMethod());
    $this->assertSame($service, (string) $request->getUri());
  }

  /**
   * An unreachable or failing IIIF server leaves the size unknown.
   */
  public function testIiifServerErrors(): void {
    [$nid, $service] = $this->createJp2Book();
    $this->iiifServer->append(
      new Response(404),
      new Response(500),
      new ConnectException('Connection refused', new PsrRequest('GET', $service)),
    );
    foreach (['404', '500', 'connect'] as $case) {
      [$width, $height] = $this->canvasSize($nid);
      $this->assertEmpty($width, $case);
      $this->assertEmpty($height, $case);
    }
    $this->assertCount(3, $this->iiifRequests);
  }

  /**
   * An answer that is not an info.json leaves the size unknown.
   */
  public function testIiifServerAnswersWithoutSize(): void {
    [$nid] = $this->createJp2Book();
    $this->iiifServer->append(
      // E.g. a proxy's HTML page or login form.
      new Response(200, ['Content-Type' => 'text/html'], '<html><body>Sign in</body></html>'),
      new Response(200, ['Content-Type' => 'application/json'], '{"@id": "x"}'),
    );
    foreach (['html', 'json without size'] as $case) {
      [$width, $height] = $this->canvasSize($nid);
      $this->assertEmpty($width, $case);
      $this->assertEmpty($height, $case);
    }
  }

  /**
   * A TIFF in a file field whose file is missing gets no size.
   */
  public function testMissingTiffInFileField(): void {
    // Use the file field as a tile source too, as the style allows.
    $view = View::load('iiif_manifest');
    $display = &$view->getDisplay('rest_export_1');
    $display['display_options']['style']['options']['iiif_tile_field']['field_media_file'] = 'field_media_file';
    $view->save();

    $book = $this->createObject('Book');
    $tiff = $this->createFile('public://missing.tif', 'image/tiff');
    $media = $this->createFileMedia($tiff, 'service');
    $this->createObject('Page 1', [
      'field_part_of' => $book,
      'field_weight' => 1,
      'field_islandora_object_media' => [$media],
    ]);
    $this->iiifServer->append(new Response(404));

    $canvases = $this->canvases($this->bookManifest($book->id()));
    $this->assertCount(1, $canvases);
    $this->assertSame('missing.tif', $canvases[0]['label']);
    $this->assertSame('image/tiff', $canvases[0]['images'][0]['resource']['format']);
    $this->assertEmpty($canvases[0]['width']);
    $this->assertEmpty($canvases[0]['height']);
  }

}

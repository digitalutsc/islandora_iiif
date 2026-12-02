<?php

namespace Drupal\Tests\islandora_iiif\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\media\MediaInterface;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the manifests the IIIF Manifest views style builds.
 *
 * These are the JSON documents Mirador loads from node/%node/book-manifest
 * (a book: one canvas per page, in page order), node/%node/manifest (one
 * item) and media/%media/manifest.
 *
 * @group islandora_iiif
 */
#[RunTestsInSeparateProcesses]
class BookManifestTest extends IiifManifestKernelTestBase {

  /**
   * The IIIF image service URL Cantaloupe serves a media's image under.
   *
   * @param \Drupal\media\MediaInterface $media
   *   The image media.
   *
   * @return string
   *   The service URL.
   */
  protected function serviceUrl(MediaInterface $media): string {
    $file_url = $media->get('field_media_image')->entity->createFileUrl(FALSE);
    return 'https://iiif.example.org/iiif/2/' . urlencode($file_url);
  }

  /**
   * A book manifest has one canvas per page, in field_weight order.
   */
  public function testBookManifest(): void {
    $book = $this->createObject('A Book of Hours');
    [, $third] = $this->createPage($book, 'Page 3', 3);
    [, $first] = $this->createPage($book, 'Page 1', 1);
    [, $second] = $this->createPage($book, 'Page 2', 2);
    // A page of another book is not in the manifest.
    $this->createPage($this->createObject('Other book'), 'Other page', 1);

    $manifest = $this->bookManifest($book->id());
    $base = 'https://localhost/node/' . $book->id();

    $this->assertSame('sc:Manifest', $manifest['@type']);
    $this->assertSame('/node/' . $book->id() . '/book-manifest', $manifest['@id']);
    $this->assertSame('http://iiif.io/api/presentation/2/context.json', $manifest['@context']);
    // islandora_iiif.settings:show_title is "none".
    $this->assertSame('', $manifest['label']);
    $this->assertSame([['label' => 'Title', 'value' => 'A Book of Hours']], $manifest['metadata']);
    $this->assertSame([
      '@context' => 'http://iiif.io/api/search/0/context.json',
      '@id' => 'https://localhost/paged-content-search/' . $book->id(),
      'profile' => 'http://iiif.io/api/search/0/search',
      'label' => 'Search inside this work',
    ], $manifest['service'][0]);
    $this->assertCount(1, $manifest['service']);

    $this->assertCount(1, $manifest['sequences']);
    $sequence = $manifest['sequences'][0];
    $this->assertSame('sc:Sequence', $sequence['@type']);
    $this->assertSame("$base/sequence/normal", $sequence['@id']);

    // Only the service files, one canvas per page, in page order. The
    // original files and the other book's page are not there.
    $canvases = $this->canvases($manifest);
    $this->assertSame(['page-1.jpg', 'page-2.jpg', 'page-3.jpg'], array_column($canvases, 'label'));

    $canvas_id = "$base/canvas/" . $first->id();
    $this->assertSame([
      '@id' => $canvas_id,
      '@type' => 'sc:Canvas',
      'label' => 'page-1.jpg',
      'height' => 1800,
      'width' => 1200,
      'images' => [
        [
          '@id' => "$base/annotation/" . $first->id(),
          '@type' => 'oa:Annotation',
          'motivation' => 'sc:painting',
          'resource' => [
            '@id' => $this->serviceUrl($first) . '/full/full/0/default.jpg',
            '@type' => 'dctypes:Image',
            'format' => 'image/jpeg',
            'height' => 1800,
            'width' => 1200,
            'service' => [
              '@id' => $this->serviceUrl($first),
              '@context' => 'http://iiif.io/api/image/2/context.json',
              'profile' => 'http://iiif.io/api/image/2/profiles/level2.json',
            ],
          ],
          'on' => $canvas_id,
        ],
      ],
    ], $canvases[0]);
    $this->assertSame("$base/canvas/" . $second->id(), $canvases[1]['@id']);
    $this->assertSame("$base/canvas/" . $third->id(), $canvases[2]['@id']);
    $this->assertSame($this->serviceUrl($third), $canvases[2]['images'][0]['resource']['service']['@id']);

    // The stored image sizes were used: the IIIF server was not asked.
    $this->assertSame([], $this->iiifRequests);
  }

  /**
   * A book without pages gives a manifest without canvases.
   */
  public function testBookWithoutPages(): void {
    $book = $this->createObject('Empty book');
    // A page without media is not a canvas either.
    $this->createObject('Page without media', [
      'field_part_of' => $book,
      'field_weight' => 1,
    ]);
    $manifest = $this->bookManifest($book->id());
    $this->assertSame('sc:Manifest', $manifest['@type']);
    $this->assertSame([], $this->canvases($manifest));
  }

  /**
   * The rights statement (a text_long field on the sites) is metadata.
   */
  public function testRightsMetadata(): void {
    $rights = 'Digital files found in the Digital Collections are meant for research and private study.';
    $book = $this->createObject('Book with rights', [
      'field_rights' => ['value' => $rights, 'format' => 'basic_html'],
    ]);
    $this->createPage($book, 'Page 1', 1);
    $manifest = $this->bookManifest($book->id());
    $this->assertSame([
      ['label' => 'Title', 'value' => 'Book with rights'],
      ['label' => 'Rights Statement', 'value' => $rights],
    ], $manifest['metadata']);
  }

  /**
   * A page with an hOCR media links it from its canvas (seeAlso).
   */
  public function testHocrSeeAlso(): void {
    $book = $this->createObject('OCRed book');
    [, , $hocr] = $this->createPage($book, 'Page 1', 1, TRUE);
    $this->createPage($book, 'Page 2', 2);

    $canvases = $this->canvases($this->bookManifest($book->id()));
    $this->assertCount(2, $canvases);
    $hocr_url = $hocr->get('field_media_file')->entity->createFileUrl(FALSE);
    $this->assertSame([
      '@id' => str_replace('http://', 'https://', $hocr_url),
      'format' => 'text/vnd.hocr+html',
      'profile' => 'http://kba.cloud/hocr-spec',
      'label' => 'hOCR embedded text',
    ], $canvases[0]['seeAlso']);
    $this->assertStringEndsWith('/page-1.hocr', $canvases[0]['seeAlso']['@id']);
    $this->assertArrayNotHasKey('seeAlso', $canvases[1]);
  }

  /**
   * The manifest label follows islandora_iiif.settings:show_title.
   */
  public function testLabel(): void {
    $title = '"Quoted" <em>title</em> & more';
    $book = $this->createObject($title);
    $this->createPage($book, 'Page 1', 1);

    $this->setIiifSettings(['show_title' => 'node']);
    $manifest = $this->bookManifest($book->id());
    // JSON needs no HTML escaping: the label is the title as entered.
    $this->assertSame($title, $manifest['label']);
    $this->assertSame($title, $manifest['metadata'][0]['value']);

    $this->setIiifSettings(['show_title' => 'view']);
    $this->assertSame('iiif_manifest', $this->bookManifest($book->id())['label']);

    $this->setIiifSettings(['show_title' => 'none']);
    $this->assertSame('', $this->bookManifest($book->id())['label']);

    // Not configured (the sites that never saved the settings form).
    $this->config('islandora_iiif.settings')->clear('show_title')->save();
    $this->assertSame('IIIF Manifest', $this->bookManifest($book->id())['label']);
  }

  /**
   * File names with spaces and other characters stay valid in URLs.
   */
  public function testFileNameEncoding(): void {
    $book = $this->createObject('Book');
    $file = $this->createFile('public://scans/Page 1 "draft" & notes.jpg', 'image/jpeg');
    $media = $this->createImageMedia($file);
    $this->createObject('Page 1', [
      'field_part_of' => $book,
      'field_weight' => 1,
      'field_islandora_object_media' => [$media],
    ]);

    $canvas = $this->canvases($this->bookManifest($book->id()))[0];
    $this->assertSame('Page 1 "draft" & notes.jpg', $canvas['label']);
    $service = $canvas['images'][0]['resource']['service']['@id'];
    $this->assertSame($this->serviceUrl($media), $service);
    // The whole file URL is one path segment of the IIIF URL.
    $identifier = substr($service, strlen('https://iiif.example.org/iiif/2/'));
    $this->assertStringNotContainsString('/', $identifier);
    $this->assertStringNotContainsString(' ', $identifier);
    $this->assertSame($file->createFileUrl(FALSE), urldecode($identifier));
  }

  /**
   * With use_relative_paths the IIIF identifier is the site-relative path.
   */
  public function testRelativePaths(): void {
    $this->setIiifSettings([
      'use_relative_paths' => TRUE,
      // A trailing slash is not doubled.
      'iiif_server' => 'https://iiif.example.org/iiif/2/',
    ]);
    $book = $this->createObject('Book');
    [, $media] = $this->createPage($book, 'Page 1', 1);

    $service = $this->canvases($this->bookManifest($book->id()))[0]['images'][0]['resource']['service']['@id'];
    $relative = ltrim($media->get('field_media_image')->entity->createFileUrl(TRUE), '/');
    $this->assertSame('https://iiif.example.org/iiif/2/' . urlencode($relative), $service);
    $this->assertStringEndsWith(urlencode('/page-1.jpg'), $service);
  }

  /**
   * A single item's manifest (node/%node/manifest) shows its own image.
   */
  public function testSingleItemManifest(): void {
    $item = $this->createObject('A photograph');
    $image = $this->createImageMedia($this->createFile('public://photo.jpg', 'image/jpeg'), 'service', 640, 480);
    $item->set('field_islandora_object_media', [$image])->save();

    $nid = $item->id();
    $manifest = $this->renderManifest("/node/$nid/manifest", 'iiif_manifest', 'rest_export_2', [$nid]);
    $this->assertSame("/node/$nid/manifest", $manifest['@id']);
    $this->assertSame('A photograph', $manifest['metadata'][0]['value']);
    $this->assertSame("https://localhost/single-page-content-search/$nid", $manifest['service'][0]['@id']);
    $canvases = $this->canvases($manifest);
    $this->assertCount(1, $canvases);
    $this->assertSame("https://localhost/node/$nid/canvas/" . $image->id(), $canvases[0]['@id']);
    $this->assertSame([640, 480], [$canvases[0]['width'], $canvases[0]['height']]);
  }

  /**
   * A media manifest (media/%media/manifest) shows the media's image.
   */
  public function testMediaManifest(): void {
    $image = $this->createImageMedia($this->createFile('public://single.jpg', 'image/jpeg'), 'service', 800, 600);
    $mid = $image->id();

    $manifest = $this->renderManifest("/media/$mid/manifest", 'media_iiif_manifest', 'rest_export_1', [$mid]);
    $this->assertSame("/media/$mid/manifest", $manifest['@id']);
    // There is no node to take metadata from.
    $this->assertSame([], $manifest['metadata']);
    $this->assertArrayNotHasKey('service', $manifest);
    $canvases = $this->canvases($manifest);
    $this->assertCount(1, $canvases);
    $this->assertSame("https://localhost/media/$mid/canvas/$mid", $canvases[0]['@id']);
    $this->assertSame($this->serviceUrl($image), $canvases[0]['images'][0]['resource']['service']['@id']);
    $this->assertArrayNotHasKey('seeAlso', $canvases[0]);
  }

  /**
   * Without an IIIF server configured the manifest is empty.
   */
  public function testNoIiifServer(): void {
    $book = $this->createObject('Book');
    $this->createPage($book, 'Page 1', 1);
    // As on a site where the settings form was never saved.
    $this->setIiifSettings(['iiif_server' => NULL]);

    $json = $this->renderManifestJson('/node/' . $book->id() . '/book-manifest', 'iiif_manifest', 'rest_export_1', [$book->id()]);
    $this->assertSame([], json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR));
  }

  /**
   * Images the visitor may not see are left out of the manifest.
   */
  public function testInaccessibleImageIsSkipped(): void {
    $book = $this->createObject('Book');
    $this->createPage($book, 'Page 1', 1);
    // A page whose service file is private and whose media is unpublished.
    $private = $this->createImageMedia($this->createFile('private://page-2.jpg', 'image/jpeg'), 'service', 1200, 1800, FALSE);
    $this->createObject('Page 2', [
      'field_part_of' => $book,
      'field_weight' => 2,
      'field_islandora_object_media' => [$private],
    ]);

    $this->assertSame(['page-1.jpg'], array_column($this->canvases($this->bookManifest($book->id())), 'label'));

    $this->setUpCurrentUser(['uid' => 3], [
      'access content',
      'view media',
      'view own unpublished media',
      'administer media',
    ]);
    $this->assertSame(['page-1.jpg', 'page-2.jpg'], array_column($this->canvases($this->bookManifest($book->id())), 'label'));
  }

  /**
   * A media whose file entity is gone is left out instead of failing.
   */
  public function testMissingFileEntity(): void {
    $book = $this->createObject('Book');
    [, $media] = $this->createPage($book, 'Page 1', 1);
    $this->createPage($book, 'Page 2', 2);
    // The file entity is deleted, the media still references it.
    \Drupal::database()->delete('file_managed')
      ->condition('fid', $media->get('field_media_image')->target_id)
      ->execute();
    \Drupal::entityTypeManager()->getStorage('file')->resetCache();
    \Drupal::entityTypeManager()->getStorage('media')->resetCache();

    $this->assertSame(['page-2.jpg'], array_column($this->canvases($this->bookManifest($book->id())), 'label'));
  }

  /**
   * An hOCR media whose file entity is gone gives no seeAlso.
   */
  public function testMissingHocrFileEntity(): void {
    $book = $this->createObject('Book');
    [, , $hocr] = $this->createPage($book, 'Page 1', 1, TRUE);
    \Drupal::database()->delete('file_managed')
      ->condition('fid', $hocr->get('field_media_file')->target_id)
      ->execute();
    \Drupal::entityTypeManager()->getStorage('file')->resetCache();

    $canvases = $this->canvases($this->bookManifest($book->id()));
    $this->assertSame(['page-1.jpg'], array_column($canvases, 'label'));
    $this->assertArrayNotHasKey('seeAlso', $canvases[0]);
  }

  /**
   * The hOCR can come from a file field of the image media itself.
   */
  public function testHocrFromField(): void {
    FieldStorageConfig::create([
      'field_name' => 'field_hocr',
      'entity_type' => 'media',
      'type' => 'file',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_hocr',
      'entity_type' => 'media',
      'bundle' => 'image',
      'label' => 'hOCR',
      'settings' => ['file_extensions' => 'hocr'],
    ])->save();
    $view = View::load('iiif_manifest');
    $default = &$view->getDisplay('default');
    $default['display_options']['fields']['field_hocr'] = [
      'id' => 'field_hocr',
      'table' => 'media__field_hocr',
      'field' => 'field_hocr',
      'relationship' => 'field_islandora_object_media',
      'plugin_id' => 'field',
      'type' => 'file_default',
    ];
    $book_display = &$view->getDisplay('rest_export_1');
    $book_display['display_options']['style']['options']['iiif_ocr_file_field'] = ['field_hocr' => 'field_hocr'];
    $view->save();

    $book = $this->createObject('Book');
    [, $first] = $this->createPage($book, 'Page 1', 1);
    [, $second] = $this->createPage($book, 'Page 2', 2);
    $this->createPage($book, 'Page 3', 3);
    $hocr = $this->createFile('public://page-1.hocr', 'text/vnd.hocr+html');
    $first->set('field_hocr', $hocr)->save();
    // The second page's hOCR file entity is gone.
    $gone = $this->createFile('public://page-2.hocr', 'text/vnd.hocr+html');
    $second->set('field_hocr', $gone)->save();
    \Drupal::database()->delete('file_managed')
      ->condition('fid', $gone->id())
      ->execute();
    \Drupal::entityTypeManager()->getStorage('file')->resetCache();
    \Drupal::entityTypeManager()->getStorage('media')->resetCache();

    $canvases = $this->canvases($this->bookManifest($book->id()));
    $this->assertSame(['page-1.jpg', 'page-2.jpg', 'page-3.jpg'], array_column($canvases, 'label'));
    $this->assertSame(str_replace('http://', 'https://', $hocr->createFileUrl(FALSE)), $canvases[0]['seeAlso']['@id']);
    $this->assertArrayNotHasKey('seeAlso', $canvases[1]);
    $this->assertArrayNotHasKey('seeAlso', $canvases[2]);
  }

  /**
   * The title of a book the visitor may not see is not shown.
   */
  public function testUnpublishedBookTitle(): void {
    $book = $this->createObject('Unpublished book title', ['status' => 0]);
    $this->createPage($book, 'Page 1', 1);
    $this->setIiifSettings(['show_title' => 'node']);

    $manifest = $this->bookManifest($book->id());
    $this->assertStringNotContainsString('Unpublished book title', json_encode($manifest));
    $this->assertSame([], $manifest['metadata']);
    $this->assertSame('IIIF Manifest', $manifest['label']);

    // An editor who can see the book sees its title.
    $this->setUpCurrentUser(['uid' => 3], ['access content', 'view media', 'bypass node access']);
    $manifest = $this->bookManifest($book->id());
    $this->assertSame('Unpublished book title', $manifest['label']);
    $this->assertSame('Unpublished book title', $manifest['metadata'][0]['value']);
  }

  /**
   * Other modules can alter the manifest and each canvas.
   */
  public function testAlterHooks(): void {
    $book = $this->createObject('Book');
    $this->createPage($book, 'Page 1', 1);
    $this->createPage($book, 'Page 2', 2);
    \Drupal::state()->set('islandora_iiif_test.alter', TRUE);

    $manifest = $this->bookManifest($book->id());
    $this->assertSame('Altered by iiif_manifest', $manifest['attribution']);
    $this->assertSame([
      'page-1.jpg (row 0, iiif_manifest)',
      'page-2.jpg (row 1, iiif_manifest)',
    ], array_column($this->canvases($manifest), 'label'));
  }

}

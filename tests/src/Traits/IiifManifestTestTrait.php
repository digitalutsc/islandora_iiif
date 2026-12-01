<?php

namespace Drupal\Tests\islandora_iiif\Traits;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\File\FileSystemInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\media\Entity\Media;
use Drupal\media\MediaInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\field\Traits\EntityReferenceFieldCreationTrait;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\views\Entity\View;

/**
 * Builds the Islandora Lite data model the manifest views run on.
 *
 * - Vocabulary "islandora_media_use" with a field_external_uri link field
 *   and the terms "Service File", "Original File" and "hOCR" (the PCDM and
 *   discoverygarden URIs the sites use).
 * - Content type "islandora_object" with field_part_of (the book a page
 *   belongs to), field_weight (page order), field_rights (text_long, as on
 *   the sites) and field_islandora_object_media (the node's media).
 * - Media types "image" (source field field_media_image) and "file" (source
 *   field field_media_file), both with field_media_use.
 * - The views "iiif_manifest" (node/%node/book-manifest and
 *   node/%node/manifest) and "media_iiif_manifest" (media/%media/manifest)
 *   from tests/fixtures, copies of the sites' views.
 */
trait IiifManifestTestTrait {

  use EntityReferenceFieldCreationTrait;
  use MediaTypeCreationTrait;

  /**
   * Media use terms keyed by "service", "original" and "hocr".
   *
   * @var \Drupal\taxonomy\TermInterface[]
   */
  protected array $mediaUse = [];

  /**
   * Creates the vocabulary, content type, media types, fields and views.
   */
  protected function setUpIslandoraModel(): void {
    Vocabulary::create([
      'vid' => 'islandora_media_use',
      'name' => 'Islandora Media Use',
    ])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_external_uri',
      'entity_type' => 'taxonomy_term',
      'type' => 'link',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_external_uri',
      'entity_type' => 'taxonomy_term',
      'bundle' => 'islandora_media_use',
      'label' => 'External URI',
    ])->save();
    $uris = [
      'service' => ['Service File', 'http://pcdm.org/use#ServiceFile'],
      'original' => ['Original File', 'http://pcdm.org/use#OriginalFile'],
      'hocr' => ['hOCR', 'https://discoverygarden.ca/use#hocr'],
    ];
    foreach ($uris as $key => [$name, $uri]) {
      $term = Term::create([
        'vid' => 'islandora_media_use',
        'name' => $name,
        'field_external_uri' => ['uri' => $uri],
      ]);
      $term->save();
      $this->mediaUse[$key] = $term;
    }

    NodeType::create(['type' => 'islandora_object', 'name' => 'Repository Item'])
      ->save();
    $this->createEntityReferenceField('node', 'islandora_object', 'field_part_of', 'Part of', 'node');
    $this->createEntityReferenceField('node', 'islandora_object', 'field_islandora_object_media', 'Media', 'media', 'default', [], -1);
    foreach (['field_weight' => 'integer', 'field_rights' => 'text_long'] as $field_name => $type) {
      FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'type' => $type,
      ])->save();
      FieldConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'bundle' => 'islandora_object',
        'label' => $field_name,
      ])->save();
    }

    $this->createMediaType('image', ['id' => 'image', 'label' => 'Image']);
    $this->createMediaType('file', ['id' => 'file', 'label' => 'File']);
    // The source fields take every extension, as Islandora's do.
    foreach (['image' => 'field_media_image', 'file' => 'field_media_file'] as $bundle => $field_name) {
      FieldConfig::loadByName('media', $bundle, $field_name)
        ->setSetting('file_extensions', 'jpg jpeg png gif jp2 tif tiff hocr html xml txt')
        ->save();
      $this->createEntityReferenceField('media', $bundle, 'field_media_use', 'Media use', 'taxonomy_term', 'default', [], -1);
    }

    foreach (['iiif_manifest', 'media_iiif_manifest'] as $view_id) {
      $path = dirname(__DIR__, 2) . "/fixtures/views.view.$view_id.yml";
      View::create(Yaml::decode(file_get_contents($path)))->save();
    }
  }

  /**
   * Sets islandora_iiif.settings.
   *
   * @param array $values
   *   Values keyed by setting name.
   */
  protected function setIiifSettings(array $values): void {
    $config = $this->config('islandora_iiif.settings');
    foreach ($values as $key => $value) {
      $config->set($key, $value);
    }
    $config->save();
  }

  /**
   * Creates a repository item node.
   *
   * @param string $title
   *   The title.
   * @param array $values
   *   Other field values.
   *
   * @return \Drupal\node\NodeInterface
   *   The saved node.
   */
  protected function createObject(string $title, array $values = []): NodeInterface {
    $node = Node::create($values + [
      'type' => 'islandora_object',
      'title' => $title,
      'status' => 1,
    ]);
    $node->save();
    return $node;
  }

  /**
   * Creates a file entity, and the file itself when content is given.
   *
   * @param string $uri
   *   The file URI.
   * @param string $mime
   *   The MIME type.
   * @param string|null $content
   *   The file content, or NULL to leave the file missing on disk.
   *
   * @return \Drupal\file\FileInterface
   *   The saved file.
   */
  protected function createFile(string $uri, string $mime, ?string $content = NULL): FileInterface {
    if ($content !== NULL) {
      $file_system = \Drupal::service('file_system');
      $directory = $file_system->dirname($uri);
      $file_system->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
      file_put_contents($uri, $content);
    }
    $file = File::create([
      'uri' => $uri,
      'filename' => basename($uri),
      'filemime' => $mime,
      'status' => 1,
    ]);
    $file->save();
    return $file;
  }

  /**
   * Creates an image media with the given use.
   *
   * @param \Drupal\file\FileInterface $file
   *   The image file.
   * @param string $use
   *   A key of $this->mediaUse.
   * @param int|null $width
   *   The stored width, or NULL for unknown (ImageItem::preSave() then reads
   *   it from the file, if the image toolkit can).
   * @param int|null $height
   *   The stored height, or NULL for unknown.
   * @param bool $published
   *   Whether the media is published.
   *
   * @return \Drupal\media\MediaInterface
   *   The saved media.
   */
  protected function createImageMedia(FileInterface $file, string $use = 'service', ?int $width = 1200, ?int $height = 1800, bool $published = TRUE): MediaInterface {
    $media = Media::create([
      'bundle' => 'image',
      'name' => $file->getFilename(),
      'status' => $published,
      'field_media_image' => [
        'target_id' => $file->id(),
        'alt' => 'Page image',
        'width' => $width,
        'height' => $height,
      ],
      'field_media_use' => [$this->mediaUse[$use]],
    ]);
    $media->save();
    return $media;
  }

  /**
   * Creates a file media with the given use.
   *
   * @param \Drupal\file\FileInterface $file
   *   The file.
   * @param string $use
   *   A key of $this->mediaUse.
   *
   * @return \Drupal\media\MediaInterface
   *   The saved media.
   */
  protected function createFileMedia(FileInterface $file, string $use): MediaInterface {
    $media = Media::create([
      'bundle' => 'file',
      'name' => $file->getFilename(),
      'status' => 1,
      'field_media_file' => ['target_id' => $file->id()],
      'field_media_use' => [$this->mediaUse[$use]],
    ]);
    $media->save();
    return $media;
  }

  /**
   * Creates a book page with a service file image and an optional hOCR.
   *
   * @param \Drupal\node\NodeInterface $book
   *   The book.
   * @param string $title
   *   The page title.
   * @param int $weight
   *   The page's position in the book.
   * @param bool $hocr
   *   Whether to add an hOCR media.
   *
   * @return array
   *   The page node, its image media and its hOCR media (or NULL).
   */
  protected function createPage(NodeInterface $book, string $title, int $weight, bool $hocr = FALSE): array {
    $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $title));
    $image = $this->createImageMedia($this->createFile("public://$slug.jpg", 'image/jpeg'));
    // The original file is not part of the manifest (the view only lists
    // service files).
    $original = $this->createImageMedia($this->createFile("public://$slug.tif", 'image/tiff'), 'original');
    $media = [$original, $image];
    $hocr_media = NULL;
    if ($hocr) {
      $hocr_media = $this->createFileMedia($this->createFile("public://$slug.hocr", 'text/vnd.hocr+html'), 'hocr');
      $media[] = $hocr_media;
    }
    $page = $this->createObject($title, [
      'field_part_of' => $book,
      'field_weight' => $weight,
      'field_islandora_object_media' => $media,
    ]);
    return [$page, $image, $hocr_media];
  }

}

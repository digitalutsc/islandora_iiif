<?php

namespace Drupal\Tests\islandora_iiif\Functional;

use Drupal\views\Views;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the settings form, the help page and the views style options form.
 *
 * @group islandora_iiif
 */
#[RunTestsInSeparateProcesses]
class AdminPagesTest extends IiifManifestBrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['help', 'views_ui'];

  /**
   * The settings form: access, fields, saving and the reachability check.
   */
  public function testSettingsForm(): void {
    $this->drupalGet('admin/config/iiif');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalLogin($this->drupalCreateUser(['access administration pages']));
    $this->drupalGet('admin/config/iiif');
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($this->drupalCreateUser([
      'administer site configuration',
      'access administration pages',
    ]));
    $this->drupalGet('admin/config/services');
    $this->assertSession()->linkExists('IIIF Settings');
    $this->clickLink('IIIF Settings');
    $this->assertSession()->addressEquals('admin/config/iiif');
    $this->assertSession()->fieldValueEquals('iiif_server', 'https://iiif.example.org/iiif/2');
    $this->assertSession()->checkboxNotChecked('use_relative_paths');
    $this->assertSession()->fieldValueEquals('show_title', 'none');

    // A server that can't be reached is refused.
    $this->submitForm(['iiif_server' => 'http://iiif.invalid/iiif/2'], 'Save configuration');
    $this->assertSession()->pageTextContains('IIIF Server does not seem to be accessible.');
    $this->assertSame('https://iiif.example.org/iiif/2', $this->config('islandora_iiif.settings')->get('iiif_server'));

    // An empty server needs no check.
    $this->submitForm([
      'iiif_server' => '',
      'use_relative_paths' => TRUE,
      'show_title' => 'node',
    ], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');
    $config = $this->config('islandora_iiif.settings');
    $this->assertSame('', $config->get('iiif_server'));
    $this->assertTrue($config->get('use_relative_paths'));
    $this->assertSame('node', $config->get('show_title'));
    $this->assertSession()->checkboxChecked('use_relative_paths');
    $this->assertSession()->fieldValueEquals('show_title', 'node');
  }

  /**
   * The help page.
   */
  public function testHelp(): void {
    $this->drupalLogin($this->drupalCreateUser(['access help pages']));
    $this->drupalGet('admin/help/islandora_iiif');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('IIIF support for Islandora');
  }

  /**
   * The style options form of the book manifest view.
   */
  public function testStyleOptionsForm(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer views']));
    $path = 'admin/structure/views/nojs/display/iiif_manifest/rest_export_1/style_options';
    $this->drupalGet($path);
    $this->assertSession()->statusCodeEquals(200);
    // The image and file fields of the view are the tile source options.
    $this->assertSession()->checkboxChecked('style_options[iiif_tile_field][field_media_image]');
    $this->assertSession()->checkboxNotChecked('style_options[iiif_tile_field][field_media_file]');
    $this->assertSession()->checkboxNotChecked('style_options[iiif_ocr_file_field][field_media_image]');
    $hocr = $this->mediaUse['hocr'];
    $this->assertSession()->fieldValueEquals('style_options[structured_text_term]', 'hOCR (' . $hocr->id() . ')');
    $this->assertSession()->fieldValueEquals('style_options[search_endpoint]', 'paged-content-search/%node');

    // The term is stored by its URI.
    $this->submitForm([
      'style_options[structured_text_term]' => 'Service File (' . $this->mediaUse['service']->id() . ')',
      'style_options[search_endpoint]' => 'search/%node',
    ], 'Apply');
    $this->submitForm([], 'Save');
    $options = $this->styleOptions('iiif_manifest', 'rest_export_1');
    $this->assertSame('http://pcdm.org/use#ServiceFile', $options['structured_text_term_uri']);
    $this->assertSame('search/%node', $options['search_endpoint']);
    $this->assertSame('field_media_image', $options['iiif_tile_field']['field_media_image']);

    // No term: hOCR comes from a field, or there is none.
    $this->drupalGet($path);
    $this->submitForm([
      'style_options[structured_text_term]' => '',
      'style_options[iiif_ocr_file_field][field_media_file]' => TRUE,
    ], 'Apply');
    $this->assertSession()->statusCodeEquals(200);
    $this->submitForm([], 'Save');
    $options = $this->styleOptions('iiif_manifest', 'rest_export_1');
    $this->assertEmpty($options['structured_text_term_uri']);
    $this->assertSame('field_media_file', $options['iiif_ocr_file_field']['field_media_file']);
    $this->drupalGet($path);
    $this->assertSession()->fieldValueEquals('style_options[structured_text_term]', '');
  }

  /**
   * The style options form of a view saved with only the tile field.
   *
   * The sites' media_iiif_manifest view stores no term or search endpoint.
   */
  public function testStyleOptionsFormWithOnlyTileField(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer views']));
    $this->drupalGet('admin/structure/views/nojs/display/media_iiif_manifest/rest_export_1/style_options');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->checkboxChecked('style_options[iiif_tile_field][field_media_image]');
    $this->assertSession()->fieldValueEquals('style_options[structured_text_term]', '');
    $this->assertSession()->fieldValueEquals('style_options[search_endpoint]', '');
    $this->submitForm([], 'Apply');
    $this->submitForm([], 'Save');
    $options = $this->styleOptions('media_iiif_manifest', 'rest_export_1');
    $this->assertSame('field_media_image', $options['iiif_tile_field']['field_media_image']);
  }

  /**
   * Returns the saved style options of a view display.
   *
   * @param string $view_id
   *   The view.
   * @param string $display_id
   *   The display.
   *
   * @return array
   *   The style options.
   */
  protected function styleOptions(string $view_id, string $display_id): array {
    \Drupal::entityTypeManager()->getStorage('view')->resetCache();
    $view = Views::getView($view_id);
    $view->setDisplay($display_id);
    return $view->display_handler->getOption('style')['options'];
  }

}

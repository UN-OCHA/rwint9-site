<?php

namespace Drupal\reliefweb_files\Plugin\Field\FieldFormatter;

use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\StringTranslation\ByteSizeMarkup;

/**
 * Plugin implementation of the 'reliefweb_file' formatter.
 *
 * @FieldFormatter(
 *   id = "reliefweb_file",
 *   label = @Translation("ReliefWeb File"),
 *   field_types = {
 *     "reliefweb_file"
 *   }
 * )
 */
class ReliefWebFile extends FormatterBase {

  /**
   * {@inheritdoc}
   */
  public function viewElements(FieldItemListInterface $items, $langcode) {
    $list = [];
    foreach ($items as $item) {
      $url = $item->getFileUrl();
      if (!empty($url)) {
        $languages = reliefweb_files_get_languages();

        $version = '';
        $language = $item->getFileLanguage();
        // We skip the "other" language (ot) because "other version" is more
        // confusing than no version indication.
        if (!empty($language) && $language !== 'ot' && isset($languages[$language])) {
          $version = $this->t('@language version', [
            '@language' => $languages[$language],
          ]);
        }

        // Migrated content may not have a page count yet (NULL), in which
        // case we don't display it.
        $page_count = $item->hasPageCount() ? $item->getPageCount() : 0;

        $list[] = [
          'item' => $item,
          'url' => $url->toString(),
          'name' => $item->getFileName(),
          'preview' => $item->renderPreview('small', TRUE),
          'label' => $item->getFileName(),
          'description' => '(' . implode(' | ', array_filter([
            mb_strtoupper($item->getFileExtension()),
            ByteSizeMarkup::create($item->getFileSize()),
            $page_count > 0 ? $this->formatPlural($page_count, '1 page', '@count pages') : '',
            implode(' - ', array_filter([
              $item->getFileDescription(),
              $version,
            ])),
          ])) . ')',
        ];
      }
    }

    // Reverse the links to have the most recent a the beginning.
    return empty($list) ? [] : [
      '#theme' => 'reliefweb_file_list',
      '#list' => $list,
    ];
  }

}

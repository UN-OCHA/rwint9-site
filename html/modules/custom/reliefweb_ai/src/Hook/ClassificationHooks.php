<?php

declare(strict_types=1);

namespace Drupal\reliefweb_ai\Hook;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ocha_content_classification\Entity\ClassificationWorkflowInterface;
use Drupal\ocha_content_classification\Plugin\ClassifierPluginInterface;
use Drupal\reliefweb_ai\Dto\ReportContentFormatDetectionResult;
use Drupal\reliefweb_ai\Dto\ReportLanguageDetectionResult;
use Drupal\reliefweb_ai\Service\ReportAttachmentTextStore;
use Drupal\reliefweb_ai\Service\ReportContentFormatDetector;
use Drupal\reliefweb_ai\Service\ReportLanguageDetector;
use Drupal\reliefweb_ai\Service\ReportPostClassificationDoneStore;

/**
 * Classification-related hooks for ReliefWeb AI.
 */
final class ClassificationHooks {

  /**
   * Constructs ClassificationHooks.
   *
   * @param \Drupal\reliefweb_ai\Service\ReportLanguageDetector $reportLanguageDetector
   *   Report language detector.
   * @param \Drupal\reliefweb_ai\Service\ReportContentFormatDetector $reportContentFormatDetector
   *   Report content format detector.
   * @param \Drupal\reliefweb_ai\Service\ReportAttachmentTextStore $reportAttachmentTextStore
   *   Request-scoped attachment stext cache.
   */
  public function __construct(
    protected readonly ReportLanguageDetector $reportLanguageDetector,
    protected readonly ReportContentFormatDetector $reportContentFormatDetector,
    protected readonly ReportAttachmentTextStore $reportAttachmentTextStore,
  ) {}

  /**
   * Apply format and language heuristics after report classification.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity being classified.
   * @param \Drupal\ocha_content_classification\Entity\ClassificationWorkflowInterface $workflow
   *   The classification workflow.
   * @param \Drupal\ocha_content_classification\Plugin\ClassifierPluginInterface $classifier
   *   The classifier plugin.
   * @param array $updated_fields
   *   Fields updated during classification so far.
   * @param array $data
   *   Additional classifier data.
   *
   * @return array|null
   *   Updated field names, or NULL.
   *
   * @todo Replace when the ocha_content_classification module handles
   *   multi-step classification.
   */
  #[Hook('ocha_content_classification_post_classify_entity')]
  public function postClassifyEntity(
    EntityInterface $entity,
    ClassificationWorkflowInterface $workflow,
    ClassifierPluginInterface $classifier,
    array $updated_fields,
    array $data,
  ): ?array {
    // Prevent processing the same entity object again in this request.
    if (ReportPostClassificationDoneStore::isDone($entity)) {
      return NULL;
    }

    // This hook currently only handles reports.
    if ($entity->getEntityTypeId() !== 'node' || $entity->bundle() !== 'report') {
      return NULL;
    }

    $supported_plugins = ['inference', 'structured_inference'];
    if (!in_array($classifier->getPluginId(), $supported_plugins, TRUE)) {
      return NULL;
    }

    if (!($entity instanceof FieldableEntityInterface)) {
      return NULL;
    }

    ReportPostClassificationDoneStore::mark($entity);

    $fields = [];
    try {
      $format_fields = $this->reportContentFormatDetector->updateContentFormat($entity);
      if (is_array($format_fields)) {
        $fields = array_merge($fields, $format_fields);
      }

      $language_fields = $this->reportLanguageDetector->updateLanguage($entity);
      if (is_array($language_fields)) {
        $fields = array_merge($fields, $language_fields);
      }
    }
    finally {
      // Clear the attachment text store for the entity to avoid memory leaks.
      $this->reportAttachmentTextStore->clearForEntity($entity);
    }

    return $fields === [] ? NULL : array_values(array_unique($fields));
  }

  /**
   * Show detection outcome notes next to simulated field values.
   */
  #[Hook('form_ocha_content_classification_simulate_form_alter')]
  public function alterSimulateForm(array &$form, FormStateInterface $form_state): void {
    $result = $form_state->get('simulation_result');
    if (
      !is_array($result)
      || empty($form['comparison']['#rows'])
      || !is_array($form['comparison']['#rows'])
    ) {
      return;
    }

    $simulated = $result['simulated'] ?? NULL;
    if (!$simulated instanceof ContentEntityInterface) {
      return;
    }

    if (
      ($result['language_detection'] ?? NULL) instanceof ReportLanguageDetectionResult
      && $simulated->hasField('field_language')
    ) {
      $language_label = (string) $simulated->get('field_language')->getFieldDefinition()->getLabel();
      $note = ReportLanguageDetector::formatSimulationNote($result['language_detection']);
      self::annotateComparisonRow($form['comparison']['#rows'], $language_label, $note);
    }

    if (
      ($result['content_format_detection'] ?? NULL) instanceof ReportContentFormatDetectionResult
      && $simulated->hasField('field_content_format')
    ) {
      $format_label = (string) $simulated->get('field_content_format')->getFieldDefinition()->getLabel();
      $note = ReportContentFormatDetector::formatSimulationNote($result['content_format_detection']);
      self::annotateComparisonRow($form['comparison']['#rows'], $format_label, $note);
    }
  }

  /**
   * Append an outcome note to a simulated comparison cell.
   *
   * @param array $rows
   *   Comparison table rows.
   * @param string $field_label
   *   Field label to match in the first column.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $note
   *   Outcome note to display.
   */
  public static function annotateComparisonRow(array &$rows, string $field_label, TranslatableMarkup $note): void {
    foreach ($rows as &$row) {
      if (!is_array($row) || (string) ($row[0] ?? '') !== $field_label) {
        continue;
      }

      $cell = $row[2] ?? NULL;
      $field_render = is_array($cell) && array_key_exists('data', $cell)
        ? $cell['data']
        : $cell;

      $row[2] = [
        'data' => [
          'value' => $field_render,
          'note' => [
            '#prefix' => ' ',
            '#type' => 'html_tag',
            '#tag' => 'em',
            '#value' => $note,
          ],
        ],
      ];
      break;
    }
  }

}

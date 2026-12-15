<?php

declare(strict_types=1);

namespace Drupal\reliefweb_ai\Enum;

use Drupal\reliefweb_ocha_ai_helper\Enum\ContentFormatLabel;

/**
 * Keys under content_format_detection.term_ids in reliefweb_ai.settings.
 */
enum ContentFormatTermKey: string {

  case NewsAndPressRelease = 'news_and_press_release';
  case SituationReport = 'situation_report';
  case Map = 'map';
  case Infographic = 'infographic';
  case Analysis = 'analysis';
  case Other = 'other';
  case Assessment = 'assessment';
  case ManualAndGuideline = 'manual_and_guideline';
  case Appeal = 'appeal';
  case UnDocument = 'un_document';
  case EvaluationAndLessonsLearned = 'evaluation_and_lessons_learned';

  /**
   * Map a helper API label to the corresponding term_ids config key.
   *
   * @param \Drupal\reliefweb_ocha_ai_helper\Enum\ContentFormatLabel $label
   *   Helper content-format label.
   *
   * @return self
   *   Matching term key.
   */
  public static function fromLabel(ContentFormatLabel $label): self {
    return match ($label) {
      ContentFormatLabel::NewsAndPressRelease => self::NewsAndPressRelease,
      ContentFormatLabel::SituationReport => self::SituationReport,
      ContentFormatLabel::Map => self::Map,
      ContentFormatLabel::Infographic => self::Infographic,
      ContentFormatLabel::Analysis => self::Analysis,
      ContentFormatLabel::Other => self::Other,
      ContentFormatLabel::Assessment => self::Assessment,
      ContentFormatLabel::ManualAndGuideline => self::ManualAndGuideline,
      ContentFormatLabel::Appeal => self::Appeal,
      ContentFormatLabel::UnDocument => self::UnDocument,
      ContentFormatLabel::EvaluationAndLessonsLearned => self::EvaluationAndLessonsLearned,
    };
  }

}

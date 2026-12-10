<?php

declare(strict_types=1);

namespace Drupal\reliefweb_ocha_ai_helper\Enum;

/**
 * Content format labels returned by ocha_ai_helper content/format/classify.
 *
 * Values match the helper model class_names / response label strings.
 */
enum ContentFormatLabel: string {

  case NewsAndPressRelease = 'News and Press Release';
  case SituationReport = 'Situation Report';
  case Map = 'Map';
  case Infographic = 'Infographic';
  case Analysis = 'Analysis';
  case Other = 'Other';
  case Assessment = 'Assessment';
  case ManualAndGuideline = 'Manual and Guideline';
  case Appeal = 'Appeal';
  case UnDocument = 'UN Document';
  case EvaluationAndLessonsLearned = 'Evaluation and Lessons Learned';

}

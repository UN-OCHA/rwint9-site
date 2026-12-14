<?php

namespace Drupal\reliefweb_moderation\Commands;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\State\StateInterface;
use Drush\Commands\DrushCommands;

/**
 * ReliefWeb Moderation Drush commandfile.
 */
class ReliefWebModerationCommands extends DrushCommands {

  /**
   * Interval unit letters mapped to SQL interval keywords.
   *
   * @var array
   */
  private const INTERVAL_UNITS = [
    'd' => 'DAY',
    'w' => 'WEEK',
    'm' => 'MONTH',
    'y' => 'YEAR',
  ];

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The state manager.
   *
   * @var \Drupal\Core\State\StateInterface
   */
  protected $state;

  /**
   * {@inheritdoc}
   */
  public function __construct(
    Connection $database,
    EntityTypeManagerInterface $entity_type_manager,
    StateInterface $state,
  ) {
    $this->database = $database;
    $this->entityTypeManager = $entity_type_manager;
    $this->state = $state;
  }

  /**
   * Update status of inactive sources to inactive or archive.
   *
   * Conditions:
   * - No currently open jobs or training.
   * - No jobs or training open during the active period.
   * - No ongoing training published during the active period.
   * - No reports created during the active report period.
   * - Published reports or job or training open during the inactive period
   *   -> inactive, otherwise -> archive.
   *
   * Periods are configurable via options (see @option entries) in the form
   * "<int><d|w|m|y>", e.g. 2m, 1y, 3w.
   *
   * @param array $options
   *   Drush options.
   *
   * @command reliefweb_moderation:update-inactive-sources
   *
   * @option dry-run If set, sources will not be updated.
   * @option active-period Jobs and trainings open during this period count the source as active. Defaults to 2m.
   * @option active-report-period Reports created during this period count the source as active. Defaults to 3y.
   * @option inactive-period Jobs and trainings open during this period count the source as inactive. Defaults to 1y.
   * @option min-source-age Skip sources created less than this period ago. Defaults to 2w.
   *
   * @default options [
   *   'dry-run' => FALSE,
   *   'active-period' => '2m',
   *   'active-report-period' => '3y',
   *   'inactive-period' => '1y',
   *   'min-source-age' => '2w',
   * ]
   *
   * @usage reliefweb_moderation:update-inactive-sources
   *   Mark sources as inactive.
   *
   * @usage reliefweb_moderation:update-inactive-sources --active-period=3m --inactive-period=2y
   *   Mark sources as inactive with custom activity periods.
   *
   * @aliases reliefweb-organizations-make-inactive,ro-mi
   *
   * @validate-module-enabled reliefweb_moderation
   */
  public function updateInactiveSources(
    array $options = [
      'dry-run' => FALSE,
      'active-period' => '2m',
      'active-report-period' => '3y',
      'inactive-period' => '1y',
      'min-source-age' => '2w',
    ],
  ) {
    if (!empty($this->state->get('system.maintenance_mode', 0))) {
      $this->logger()->warning(dt('Maintenance mode, aborting.'));
      return TRUE;
    }

    $active_period = $this->parseIntervalOption('active-period', $options['active-period']);
    $active_report_period = $this->parseIntervalOption('active-report-period', $options['active-report-period']);
    $inactive_period = $this->parseIntervalOption('inactive-period', $options['inactive-period']);
    $min_source_age = $this->parseIntervalOption('min-source-age', $options['min-source-age']);

    if ($this->intervalToDays($inactive_period) < $this->intervalToDays($active_period)) {
      $this->logger()->warning(dt('The --inactive-period (@inactive) is shorter than the --active-period (@active): activity counted as inactive is also counted as active, so sources with such activity are never marked as inactive.', [
        '@inactive' => $options['inactive-period'],
        '@active' => $options['active-period'],
      ]));
    }

    // Retrieve sources with status to update.
    $sources = $this->database->query("
      SELECT
        query.id AS id,
        query.status AS status
      FROM (
        SELECT
          subquery.id,
          CASE
            WHEN subquery.active > 0 THEN 'active'
            WHEN subquery.inactive > 0 THEN 'inactive'
            ELSE 'archive'
          END AS status,
          subquery.current_status AS current_status
        FROM (
          SELECT
            tfd.tid AS id,
            tfd.moderation_status AS current_status,
            SUM(CASE
              # Published jobs or training.
              WHEN n.type IN ('job', 'training') AND n.status = 1 THEN 1
              # Jobs that were open during the past {$active_period}.
              WHEN n.type = 'job' AND UNIX_TIMESTAMP(fjcd.field_job_closing_date_value) > UNIX_TIMESTAMP(NOW() - INTERVAL $active_period) THEN 1
              # Training that were open during the past {$active_period}.
              WHEN n.type = 'training' AND UNIX_TIMESTAMP(frd.field_registration_deadline_value) > UNIX_TIMESTAMP(NOW() - INTERVAL $active_period) THEN 1
              # Reports created during the past {$active_report_period}.
              WHEN n.type = 'report' AND n.created > UNIX_TIMESTAMP(NOW() - INTERVAL $active_report_period) THEN 1
              # Ongoing training that were published during the past {$active_period}.
              WHEN n.type = 'training' AND frd.field_registration_deadline_value IS NULL AND (
                  SELECT MAX(tnr.revision_timestamp)
                  FROM node_field_revision AS tnfr
                  INNER JOIN node_revision AS tnr
                  ON tnr.vid = tnfr.vid
                  WHERE tnfr.moderation_status = 'published'
                    AND tnfr.nid = n.nid
                ) > UNIX_TIMESTAMP(NOW() - INTERVAL $active_period) THEN 1
              ELSE 0
            END) AS active,
            SUM(CASE
              # Jobs that were open during the past {$inactive_period}.
              WHEN n.type = 'job' AND UNIX_TIMESTAMP(fjcd.field_job_closing_date_value) > UNIX_TIMESTAMP(NOW() - INTERVAL $inactive_period) THEN 1
              # Training that were open during the past {$inactive_period}.
              WHEN n.type = 'training' AND UNIX_TIMESTAMP(frd.field_registration_deadline_value) > UNIX_TIMESTAMP(NOW() - INTERVAL $inactive_period) THEN 1
              # Published reports.
              WHEN n.type = 'report' AND n.status = 1 THEN 1
              # Ongoing training that were published during the past {$inactive_period}.
              WHEN n.type = 'training' AND frd.field_registration_deadline_value IS NULL AND (
                  SELECT MAX(tnr.revision_timestamp)
                  FROM node_field_revision AS tnfr
                  INNER JOIN node_revision AS tnr
                  ON tnr.vid = tnfr.vid
                  WHERE tnfr.moderation_status = 'published'
                    AND tnfr.nid = n.nid
                ) > UNIX_TIMESTAMP(NOW() - INTERVAL $inactive_period) THEN 1
              ELSE 0
            END) AS inactive
          FROM taxonomy_term_field_data AS tfd
          LEFT JOIN node__field_source AS fs
            ON fs.field_source_target_id = tfd.tid
          LEFT JOIN node_field_data AS n
            ON n.nid = fs.entity_id
            AND n.type IN ('job', 'training', 'report')
          LEFT JOIN node__field_job_closing_date AS fjcd
            ON fjcd.entity_id = fs.entity_id
          LEFT JOIN node__field_registration_deadline AS frd
            ON frd.entity_id = fs.entity_id
          WHERE tfd.vid = 'source'
            # Skip blocked or duplicate sources.
            AND tfd.moderation_status IN ('active', 'inactive', 'archive')
            # Skip sources created less than {$min_source_age} ago.
            AND tfd.created < UNIX_TIMESTAMP(NOW() - INTERVAL $min_source_age)
          GROUP BY tfd.tid
        ) AS subquery
      ) AS query
      WHERE query.status IN ('inactive', 'archive') AND query.status <> query.current_status
    ")?->fetchAllKeyed(0, 1) ?? [];

    if (empty($sources)) {
      $this->logger()->info(dt('No sources to update'));
      return TRUE;
    }

    $dry_run = !empty($options['dry-run']);
    $storage = $this->entityTypeManager->getStorage('taxonomy_term');
    $count = 0;

    foreach ($sources as $id => $status) {
      $source = $storage->load($id);
      if (!empty($source)) {
        if (!$dry_run) {
          $source->notifications_content_disable = TRUE;
          $source->setModerationStatus($status);
          $source->setNewRevision(TRUE);
          $source->updateRevisionLogMessage('Automatic status update due to inactivity.', 'replace', FALSE);
          $source->setRevisionUserId(2);
          $source->setRevisionCreationTime(time());
          $source->save();
        }
        $count++;
      }
    }

    $this->logger()->info(dt('Updated @count sources', [
      '@count' => $count,
    ]));
    return TRUE;
  }

  /**
   * Parse an interval option value in the form "<int><d|w|m|y>".
   *
   * @param string $name
   *   The option name, for error messages.
   * @param mixed $value
   *   The option value, e.g. "2m".
   *
   * @return string
   *   The SQL interval expression, e.g. "2 MONTH".
   */
  private function parseIntervalOption(string $name, mixed $value): string {
    if (!is_string($value) || !preg_match('/^(\d+)([dwmy])$/', $value, $matches) || (int) $matches[1] === 0) {
      throw new \InvalidArgumentException(dt('Invalid value "@value" for the --@name option. Expected a positive integer followed by d, w, m or y, e.g. "@example".', [
        '@value' => (string) $value,
        '@name' => $name,
        '@example' => '2m',
      ]));
    }
    return (int) $matches[1] . ' ' . static::INTERVAL_UNITS[$matches[2]];
  }

  /**
   * Convert a parsed interval expression to an approximate number of days.
   *
   * @param string $interval
   *   The interval expression, e.g. "2 MONTH".
   *
   * @return int
   *   The approximate number of days in the interval.
   */
  private function intervalToDays(string $interval): int {
    [$value, $unit] = explode(' ', $interval);
    $unit_days = [
      'DAY' => 1,
      'WEEK' => 7,
      'MONTH' => 30,
      'YEAR' => 365,
    ];
    return (int) $value * $unit_days[$unit];
  }

}

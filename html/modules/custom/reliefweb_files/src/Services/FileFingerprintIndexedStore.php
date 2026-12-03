<?php

declare(strict_types=1);

namespace Drupal\reliefweb_files\Services;

use Drupal\file\Entity\File;

/**
 * Per-request store of files whose fingerprint was indexed successfully.
 *
 * A file can be saved more than once while a node is submitted, and each save
 * triggers fingerprint indexing. Remembering the file objects already indexed
 * during the request avoids extracting and indexing the same content twice.
 * The store lives only for the request, so it never suppresses indexing on a
 * later request.
 */
final class FileFingerprintIndexedStore {

  /**
   * Files indexed during the current request.
   *
   * @var \WeakMap<\Drupal\file\Entity\File, true>|null
   */
  private static ?\WeakMap $indexed = NULL;

  /**
   * Whether the file's fingerprint was indexed during this request.
   *
   * @param \Drupal\file\Entity\File $file
   *   The file entity.
   *
   * @return bool
   *   TRUE if the file was indexed successfully during this request.
   */
  public static function isIndexed(File $file): bool {
    return self::indexed()->offsetExists($file);
  }

  /**
   * Marks the file's fingerprint as indexed during this request.
   *
   * @param \Drupal\file\Entity\File $file
   *   The file entity.
   */
  public static function markIndexed(File $file): void {
    self::indexed()[$file] = TRUE;
  }

  /**
   * Forgets every file indexed during this request.
   *
   * Used by tests so the static store does not leak between test cases.
   */
  public static function reset(): void {
    self::$indexed = NULL;
  }

  /**
   * Returns the per-request indexed-file map.
   *
   * @return \WeakMap<\Drupal\file\Entity\File, true>
   *   The indexed-file map.
   */
  private static function indexed(): \WeakMap {
    return self::$indexed ??= new \WeakMap();
  }

}

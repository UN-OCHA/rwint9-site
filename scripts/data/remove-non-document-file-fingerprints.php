<?php

/**
 * @file
 * Remove file fingerprints for files that are not fingerprinted anymore.
 *
 * Only files whose MIME type has a text extraction command are fingerprinted
 * (see ReliefWebFileDuplication::getFingerprintMimetypes()). Earlier versions
 * also indexed preview images and other files, which are now removed from the
 * fingerprint index by this script.
 *
 * Run with:
 *   drush php:script scripts/data/remove-non-document-file-fingerprints.php
 */

$duplication = \Drupal::service('reliefweb_files.file_duplication');
$mimetypes = $duplication->getFingerprintMimetypes();

if (empty($mimetypes)) {
  print "No text extraction MIME types are configured. Aborting.\n";
  return;
}

print "Fingerprinted MIME types: " . implode(', ', $mimetypes) . "\n";

$storage = \Drupal::entityTypeManager()->getStorage('file');
$last_fid = 0;
$removed = 0;
$not_removed = 0;

// Page through the files by ID so that the loop always makes progress.
while (TRUE) {
  $fids = \Drupal::entityQuery('file')
    ->accessCheck(FALSE)
    ->condition('fid', $last_fid, '>')
    ->condition('filemime', $mimetypes, 'NOT IN')
    ->sort('fid')
    ->range(0, 200)
    ->execute();

  if (empty($fids)) {
    break;
  }

  foreach ($storage->loadMultiple($fids) as $file) {
    // deleteFileFingerprint() returns FALSE when there is no document to
    // delete, so "not removed" includes files that were never indexed.
    if ($duplication->deleteFileFingerprint($file)) {
      $removed++;
    }
    else {
      $not_removed++;
    }
  }

  $last_fid = (int) end($fids);
  print "Processed up to file ID $last_fid (removed: $removed, not removed: $not_removed)\n";
}

print "Done. Removed: $removed. Not removed (no document or error): $not_removed.\n";

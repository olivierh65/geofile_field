<?php

declare(strict_types=1);

namespace Drupal\geofile_field;

/**
 * Incremental GeoJSON FeatureCollection reader.
 *
 * Reads a FeatureCollection file feature by feature without loading the
 * whole document in memory (no json_decode of the full blob). Suitable
 * for 20-50 MB files: memory peak stays proportional to the largest
 * single feature, not to the file size.
 *
 * Limitations (documented, phase 1): top-level object must be a
 * FeatureCollection with a "features" array; features are JSON objects
 * on any layout (pretty or compact). Nested braces inside strings are
 * handled (escaped quotes respected).
 */
class GeoJsonStreamReader {

  /**
   * Opens a file for streaming.
   *
   * @param string $uri
   *   A Drupal stream wrapper URI (e.g. public://geojson/foo.geojson)
   *   or a plain filesystem path.
   *
   * @return resource
   *   A readable binary stream.
   *
   * @throws \InvalidArgumentException
   *   If the file cannot be opened.
   */
  public static function open(string $uri) {
    $handle = @fopen($uri, 'rb');
    if ($handle === FALSE) {
      throw new \InvalidArgumentException("Cannot open GeoJSON file: $uri");
    }
    return $handle;
  }

  /**
   * Iterates over features of a FeatureCollection stream.
   *
   * @param resource $handle
   *   Stream positioned at the start of the file.
   *
   * @return \Generator
   *   Yields decoded feature arrays, one by one.
   *
   * @throws \RuntimeException
   *   If the document is not a FeatureCollection or a feature is invalid.
   */
  public static function readFeatures($handle): \Generator {
    // Phase 1: locate the "features" array start. Returns the unread
    // remainder of the buffer (everything after the opening '[').
    $remainder = self::seekFeaturesArray($handle);
    if ($remainder === NULL) {
      throw new \RuntimeException('Not a GeoJSON FeatureCollection (no "features" array found).');
    }
    // Phase 2: yield each top-level object of the array.
    yield from self::readArrayObjects($handle, $remainder);
  }

  /**
   * Counts features without materializing them (for Batch totals).
   *
   * @param resource $handle
   *   Stream positioned at the start of the file.
   *
   * @return int
   *   Number of top-level features.
   */
  public static function countFeatures($handle): int {
    $count = 0;
    foreach (self::readFeatures($handle) as $feature) {
      $count++;
      unset($feature);
    }
    return $count;
  }

  /**
   * Locates the opening bracket of the "features" array.
   *
   * Reads the whole preamble into memory (headers are small: type,
   * name, crs...). The features themselves are never buffered here.
   *
   * @param resource $handle
   *   Stream positioned at the start of the file.
   *
   * @return string|null
   *   The unread remainder of the stream (everything after '['),
   *   or NULL if the features array was not located.
   */
  protected static function seekFeaturesArray($handle): ?string {
    rewind($handle);
    $preamble = '';
    $inString = FALSE;
    $escaped = FALSE;
    // The preamble ({"type": ..., "features": [) is small; cap it to
    // detect malformed files without reading gigabytes.
    $maxPreamble = 1048576;
    while (!feof($handle)) {
      $chunk = fread($handle, 8192);
      if ($chunk === FALSE || $chunk === '') {
        break;
      }
      $preamble .= $chunk;
      if (strlen($preamble) > $maxPreamble) {
        return NULL;
      }
      $match = self::findFeaturesBracket($preamble);
      if ($match !== NULL) {
        return substr($preamble, $match);
      }
    }
    $match = self::findFeaturesBracket($preamble);
    return $match !== NULL ? substr($preamble, $match) : NULL;
  }

  /**
   * Finds the offset just after the opening '[' of "features".
   *
   * @param string $text
   *   Text to scan.
   *
   * @return int|null
   *   Offset after '[', or NULL if not found yet.
   */
  protected static function findFeaturesBracket(string $text): ?int {
    $len = strlen($text);
    $inString = FALSE;
    $escaped = FALSE;
    for ($i = 0; $i < $len; $i++) {
      $c = $text[$i];
      if ($inString) {
        if ($escaped) {
          $escaped = FALSE;
        }
        elseif ($c === '\\') {
          $escaped = TRUE;
        }
        elseif ($c === '"') {
          $inString = FALSE;
        }
        continue;
      }
      if ($c === '"') {
        // Opening quote of a key: check for "features".
        if (substr($text, $i + 1, 8) === 'features' && ($i + 9) < $len && $text[$i + 9] === '"') {
          $j = $i + 10;
          while ($j < $len && ($text[$j] === ' ' || $text[$j] === "\t" || $text[$j] === "\n" || $text[$j] === "\r")) {
            $j++;
          }
          if ($j < $len && $text[$j] === ':') {
            $j++;
            while ($j < $len && ($text[$j] === ' ' || $text[$j] === "\t" || $text[$j] === "\n" || $text[$j] === "\r")) {
              $j++;
            }
            if ($j < $len && $text[$j] === '[') {
              return $j + 1;
            }
            // Colon found but '[' not yet in buffer: need more data,
            // unless we are at end (handled by caller re-scanning).
            return NULL;
          }
        }
        $inString = TRUE;
      }
    }
    return NULL;
  }

  /**
   * Reads top-level JSON objects of the current array.
   *
   * @param resource $handle
   *   The stream (positioned after the opening '[').
   * @param string $remainder
   *   Already-read data after '[' (may contain the first features).
   *
   * @return \Generator
   *   Decoded objects.
   */
  protected static function readArrayObjects($handle, string $remainder = ''): \Generator {
    $buffer = $remainder;
    $pos = 0;
    // Prime: skip whitespace, handle empty array.
    $c = self::nextSignificantChar($handle, $buffer, $pos);
    if ($c === ']') {
      return;
    }
    // $c must be '{' (start of first feature); push back logically.
    while (TRUE) {
      if ($c === NULL) {
        return;
      }
      if ($c === ']') {
        return;
      }
      if ($c !== '{') {
        throw new \RuntimeException('Invalid FeatureCollection: expected feature object.');
      }
      $json = self::readBalancedObject($handle, $buffer, $pos, $c);
      $feature = json_decode($json, TRUE);
      if (!is_array($feature)) {
        throw new \RuntimeException('Invalid feature JSON: ' . json_last_error_msg());
      }
      yield $feature;
      unset($json, $feature);
      // After an object: expect ',' (more) or ']' (end).
      $c = self::nextSignificantChar($handle, $buffer, $pos);
      if ($c === ',') {
        $c = self::nextSignificantChar($handle, $buffer, $pos);
        continue;
      }
    }
  }

  /**
   * Reads one balanced {...} object starting at the current char.
   *
   * @param resource $handle
   *   The stream.
   * @param string $buffer
   *   Read buffer (by reference).
   * @param int $pos
   *   Current position in buffer (by reference).
   * @param string $first
   *   The already-consumed opening brace.
   *
   * @return string
   *   The raw JSON of the object.
   */
  protected static function readBalancedObject($handle, string &$buffer, int &$pos, string $first): string {
    $out = $first;
    $depth = 1;
    $inString = FALSE;
    $escaped = FALSE;
    while (TRUE) {
      if ($pos >= strlen($buffer)) {
        if (feof($handle)) {
          throw new \RuntimeException('Unexpected end of file inside feature object.');
        }
        $chunk = fread($handle, 65536);
        if ($chunk === FALSE || $chunk === '') {
          throw new \RuntimeException('Unexpected end of file inside feature object.');
        }
        $buffer .= $chunk;
        // Trim consumed head to bound memory.
        if ($pos > 1048576) {
          $buffer = substr($buffer, $pos);
          $pos = 0;
        }
      }
      $c = $buffer[$pos++];
      $out .= $c;
      if ($inString) {
        if ($escaped) {
          $escaped = FALSE;
        }
        elseif ($c === '\\') {
          $escaped = TRUE;
        }
        elseif ($c === '"') {
          $inString = FALSE;
        }
        continue;
      }
      if ($c === '"') {
        $inString = TRUE;
      }
      elseif ($c === '{') {
        $depth++;
      }
      elseif ($c === '}') {
        $depth--;
        if ($depth === 0) {
          return $out;
        }
      }
    }
  }

  /**
   * Returns the next non-whitespace char, consuming it.
   */
  protected static function nextSignificantChar($handle, string &$buffer, int &$pos): ?string {
    while (TRUE) {
      if ($pos >= strlen($buffer)) {
        if (feof($handle)) {
          return NULL;
        }
        $chunk = fread($handle, 8192);
        if ($chunk === FALSE || $chunk === '') {
          return NULL;
        }
        $buffer .= $chunk;
      }
      $c = $buffer[$pos++];
      if ($c === ' ' || $c === "\t" || $c === "\n" || $c === "\r") {
        continue;
      }
      return $c;
    }
  }

}

<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Report;

/**
 * Formats numbers the way the reader's language writes them.
 *
 * A report translated into Spanish that still prints "1,008" and "101.5 ms"
 * reads as half-finished, and worse, the separators mean the opposite of what
 * a Spanish reader expects: 1,008 is one point zero zero eight.
 *
 * The intl extension is used when it is available, because it knows every
 * locale's conventions. Where it is not, the fallback covers the split that
 * actually matters: languages that group with a full stop and decimalise with
 * a comma, and those that do the reverse.
 */
final class Localised {

  /**
   * Languages that write 1.008,5 rather than 1,008.5.
   */
  private const COMMA_DECIMAL = [
    'es', 'ca', 'gl', 'eu', 'pt', 'pt-br', 'pt-pt', 'it', 'de', 'nl', 'fr',
    'da', 'fi', 'sv', 'nb', 'nn', 'is', 'pl', 'cs', 'sk', 'sl', 'hr', 'sr',
    'bs', 'ro', 'bg', 'ru', 'uk', 'be', 'lt', 'lv', 'et', 'hu', 'el', 'tr',
    'id', 'vi', 'af', 'sq',
  ];

  /**
   * Formats a number for display.
   *
   * @param int|float $value
   *   The value.
   * @param int $decimals
   *   How many decimal places to show.
   *
   * @return string
   *   The formatted number.
   */
  public static function number(int|float $value, int $decimals = 0): string {
    $langcode = self::langcode();

    if (class_exists('\NumberFormatter')) {
      $formatter = new \NumberFormatter($langcode, \NumberFormatter::DECIMAL);
      $formatter->setAttribute(\NumberFormatter::FRACTION_DIGITS, $decimals);
      $formatted = $formatter->format($value);
      if ($formatted !== FALSE) {
        return $formatted;
      }
    }

    $comma = in_array(strtolower(explode('-', $langcode)[0]), self::COMMA_DECIMAL, TRUE);

    return $comma
      ? number_format((float) $value, $decimals, ',', '.')
      : number_format((float) $value, $decimals, '.', ',');
  }

  /**
   * Formats a duration in milliseconds.
   *
   * @param float|null $ms
   *   The duration, or NULL when there is none.
   *
   * @return string
   *   The formatted duration, or a dash.
   */
  public static function milliseconds(?float $ms): string {
    return $ms === NULL ? '—' : self::number($ms, 1) . ' ms';
  }

  /**
   * Formats a size in bytes for display.
   *
   * Kept deliberately coarse. The reader is deciding whether payload sizes are
   * worth attention, not auditing an invoice, and "412 KB" answers that where
   * "421,888" does not.
   *
   * @param int $bytes
   *   The size in bytes.
   *
   * @return string
   *   The formatted size.
   */
  public static function bytes(int $bytes): string {
    if ($bytes < 1024) {
      return self::number($bytes) . ' B';
    }
    if ($bytes < 1024 * 1024) {
      return self::number($bytes / 1024, 1) . ' KB';
    }

    return self::number($bytes / (1024 * 1024), 1) . ' MB';
  }

  /**
   * Returns the language the interface is currently being rendered in.
   *
   * @return string
   *   A language code, defaulting to English when Drupal is not available.
   */
  private static function langcode(): string {
    try {
      return \Drupal::languageManager()->getCurrentLanguage()->getId();
    }
    catch (\Throwable) {
      return 'en';
    }
  }

}

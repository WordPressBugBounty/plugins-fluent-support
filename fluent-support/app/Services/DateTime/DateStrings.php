<?php

namespace FluentSupport\App\Services\DateTime;

use FluentSupport\App\Services\Helper;

/**
 * Every date string and format the admin app renders with.
 */
class DateStrings
{
    /**
     * Cached per locale, because a request can switch locale.
     */
    public static function all()
    {
        static $cached = [];

        // Fluent Support's own dates: English names and the app's formats, as before this setting.
        if (!static::usesWordPressFormats()) {
            return apply_filters('fluent_support/date_time_strings', ['locale' => 'en_US', 'formats' => []]);
        }

        $locale = determine_locale();

        if (!isset($cached[$locale])) {
            $cached[$locale] = static::names() + [
                'relative'   => static::relativeTimes(),
                'datepicker' => static::datepicker(),
                'formats'    => DayjsFormatter::formats(),
            ];
        }

        /**
         * Filter the date strings of the admin app. An English `locale` keeps the app's English dates.
         *
         * @param array $strings
         */
        return apply_filters('fluent_support/date_time_strings', $cached[$locale]);
    }

    /**
     * Whether the language declines a month name beside a day, as wp_maybe_decline_date() asks.
     */
    public static function declinesMonths()
    {
        // phpcs:ignore WordPress.WP.I18n -- WordPress core string, in core's own text domain.
        return _x('off', 'decline months names: on or off', 'default') === 'on';
    }

    /**
     * "3 hours ago" (or "in 3 hours") for text the server sends: the plugin's own "%s ago"
     * around WordPress's human_time_diff().
     *
     * @param string $dateTime Site time, as stored
     * @return string
     */
    public static function timeAgo($dateTime)
    {
        $timestamp = strtotime((string) $dateTime);
        if (!$timestamp) {
            return (string) $dateTime;
        }

        $now = current_time('timestamp');
        $diff = human_time_diff($timestamp, $now);

        if ($timestamp > $now) {
            /* translators: %s: Human-readable time difference, e.g. "5 mins" */
            return sprintf(__('in %s', 'fluent-support'), $diff);
        }

        /* translators: %s: Human-readable time difference, e.g. "2 hours" */
        return sprintf(__('%s ago', 'fluent-support'), $diff);
    }

    /**
     * A stored site-time date for display: in the WordPress date and time format, translated,
     * or as stored when the Date and Time Format setting is Fluent Support; '' for none.
     *
     * @param string|null $dateTime
     * @return string
     */
    public static function siteDateTime($dateTime)
    {
        if (!$dateTime || strpos((string) $dateTime, '0000-00-00') === 0) {
            return '';
        }

        if (!static::usesWordPressFormats()) {
            return (string) $dateTime;
        }

        return (string) mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $dateTime);
    }

    public static function usesWordPressFormats()
    {
        // Read from the saved option: a site that never saved the setting keeps Fluent Support's own dates.
        $saved = Helper::getOption('global_business_settings', []);

        return is_array($saved) && ($saved['date_time_format_source'] ?? '') === 'wordpress';
    }

    protected static function names()
    {
        global $wp_locale;

        return [
            'locale'         => determine_locale(),
            'start_of_week'  => (int) get_option('start_of_week', 1),
            'months'         => array_values($wp_locale->month),
            'monthsShort'    => array_values($wp_locale->month_abbrev),
            'weekdays'       => array_values($wp_locale->weekday),
            'weekdaysShort'  => array_values($wp_locale->weekday_abbrev),
            'monthsGenitive' => static::declinesMonths() ? array_values($wp_locale->month_genitive) : [],
            'meridiem'       => $wp_locale->meridiem,
        ];
    }

    /**
     * Relative times: the plugin's translation, else WordPress core's (6.4+), else empty (the app stays on English).
     */
    protected static function relativeTimes()
    {
        $source = [
            'future' => 'in %s', 'past' => '%s ago', 's' => 'a few seconds',
            'm' => 'a minute', 'mm' => '%d minutes', 'h' => 'an hour', 'hh' => '%d hours',
            'd' => 'a day', 'dd' => '%d days', 'M' => 'a month', 'MM' => '%d months',
            'y' => 'a year', 'yy' => '%d years',
        ];

        // The context keeps "%s ago", already translated elsewhere, from mixing with untranslated units.
        $plugin = [
            /* translators: %s is a duration, e.g. "in 5 minutes" */
            'future' => _x('in %s', 'relative time', 'fluent-support'),
            /* translators: %s is a human-readable time difference, e.g. "5 minutes ago" */
            'past'   => _x('%s ago', 'relative time', 'fluent-support'),
            's'      => _x('a few seconds', 'relative time', 'fluent-support'),
            'm'      => _x('a minute', 'relative time', 'fluent-support'),
            /* translators: %d is a number. Used inside "%s ago" and "in %s" */
            'mm'     => _x('%d minutes', 'relative time', 'fluent-support'),
            'h'      => _x('an hour', 'relative time', 'fluent-support'),
            /* translators: %d is a number. Used inside "%s ago" and "in %s" */
            'hh'     => _x('%d hours', 'relative time', 'fluent-support'),
            'd'      => _x('a day', 'relative time', 'fluent-support'),
            /* translators: %d is a number. Used inside "%s ago" and "in %s" */
            'dd'     => _x('%d days', 'relative time', 'fluent-support'),
            'M'      => _x('a month', 'relative time', 'fluent-support'),
            /* translators: %d is a number. Used inside "%s ago" and "in %s" */
            'MM'     => _x('%d months', 'relative time', 'fluent-support'),
            'y'      => _x('a year', 'relative time', 'fluent-support'),
            /* translators: %d is a number. Used inside "%s ago" and "in %s" */
            'yy'     => _x('%d years', 'relative time', 'fluent-support'),
        ];

        // One untranslated text would mix two languages in a phrase. Only the French "%d minutes"
        // equals the English one in a full translation.
        $isTranslated = function ($texts, $source) {
            $same = array_intersect_assoc($texts, $source);
            if (preg_match('/^fr(_|$)/', determine_locale())) {
                unset($same['mm']);
            }
            return !$same;
        };

        if ($isTranslated($plugin, $source)) {
            return $plugin;
        }

        $source = array_merge($source, ['future' => '%s from now', 's' => 'a second', 'ss' => '%d seconds']);
        $core = [];
        foreach ($source as $unit => $text) {
            // phpcs:ignore WordPress.WP.I18n -- WordPress core strings, translated in core's own text domain.
            $core[$unit] = translate($text, 'default');
        }

        return $isTranslated($core, $source) ? $core : [];
    }

    /**
     * Element Plus date picker text; the English equals Element Plus's own.
     */
    protected static function datepicker()
    {
        return [
            'now'                => __('Now', 'fluent-support'),
            'today'              => __('Today', 'fluent-support'),
            'cancel'             => __('Cancel', 'fluent-support'),
            'clear'              => __('Clear', 'fluent-support'),
            'confirm'            => __('OK', 'fluent-support'),
            'dateTablePrompt'    => __('Use the arrow keys and enter to select the day of the month', 'fluent-support'),
            'monthTablePrompt'   => __('Use the arrow keys and enter to select the month', 'fluent-support'),
            'quarterTablePrompt' => __('Use the arrow keys and enter to select the quarter', 'fluent-support'),
            'yearTablePrompt'    => __('Use the arrow keys and enter to select the year', 'fluent-support'),
            'selectedDate'       => __('Selected date', 'fluent-support'),
            'selectDate'         => __('Select date', 'fluent-support'),
            'selectTime'         => __('Select time', 'fluent-support'),
            'startDate'          => __('Start Date', 'fluent-support'),
            'startTime'          => __('Start Time', 'fluent-support'),
            'endDate'            => __('End Date', 'fluent-support'),
            'endTime'            => __('End Time', 'fluent-support'),
            'prevYear'           => __('Previous Year', 'fluent-support'),
            'nextYear'           => __('Next Year', 'fluent-support'),
            'prevMonth'          => __('Previous Month', 'fluent-support'),
            'nextMonth'          => __('Next Month', 'fluent-support'),
        ];
    }
}

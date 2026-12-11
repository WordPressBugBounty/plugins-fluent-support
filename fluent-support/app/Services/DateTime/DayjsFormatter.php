<?php

namespace FluentSupport\App\Services\DateTime;

/**
 * Converts WordPress (PHP) date formats to Day.js for the admin app.
 */
class DayjsFormatter
{
    // PHP date tokens with an exact Day.js equivalent.
    protected static $tokenMap = [
        'd' => 'DD', 'D' => 'ddd', 'j' => 'D', 'l' => 'dddd',
        'F' => 'MMMM', 'm' => 'MM', 'M' => 'MMM', 'n' => 'M',
        'Y' => 'YYYY', 'y' => 'YY',
        'a' => 'a', 'A' => 'A', 'g' => 'h', 'G' => 'H', 'h' => 'hh', 'H' => 'HH', 'i' => 'mm', 's' => 'ss',
    ];

    /**
     * The site's formats in Day.js tokens; '' where the app must keep its own.
     *
     * date_medium and date_short are for compact places: month name shortened,
     * date_short also without the year, both without weekday, in the site's own order.
     */
    public static function formats()
    {
        $date = static::dayFirst((string) get_option('date_format'));
        $full = static::convert($date);
        $medium = $full ? static::mediumFormat($date) : '';

        $formats = [
            'date'        => $full,
            'date_medium' => static::convert($medium),
            'date_short'  => static::convert($medium === '' ? '' : static::dropTokens($medium, 'Yy', true)),
            'time'        => static::convert((string) get_option('time_format')),
        ];
        $formats['date_time'] = $formats['date'] && $formats['time'] ? $formats['date'] . ' ' . $formats['time'] : '';

        return $formats;
    }

    /**
     * @param string $format PHP date format
     * @return string '' when any part has no Day.js equivalent, so the app keeps its own format
     */
    public static function convert($format)
    {
        if (trim($format) === '' || preg_match('/[\[\]]/', $format)) {
            return '';
        }

        // Whole UTF-8 characters, so an escaped "\à" is not cut in half; false for broken UTF-8.
        $chars = preg_split('//u', $format, -1, PREG_SPLIT_NO_EMPTY);
        if (!$chars) {
            return '';
        }

        $out = '';
        $last = '';
        $length = count($chars);

        for ($i = 0; $i < $length; $i++) {
            $char = $chars[$i];
            $token = '';

            if ($char === '\\') {
                if (++$i >= $length) {
                    return '';
                }
                $out .= '[' . $chars[$i] . ']';
            } elseif (isset(static::$tokenMap[$char])) {
                $token = static::$tokenMap[$char];
                if ($char === 'j' && $i + 1 < $length && $chars[$i + 1] === 'S') {
                    $token = 'Do';
                    $i++;
                }
                // Day.js reads touching tokens of one letter as one: "MM" + "MMMM".
                if ($last && $last[0] === $token[0] && $token !== 'a' && $token !== 'A') {
                    return '';
                }
                $out .= $token;
            } elseif (preg_match('/[A-Za-z]/', $char)) {
                return '';
            } else {
                $out .= $char;
            }

            $last = $token;
        }

        return $out;
    }

    /**
     * Where months decline, WordPress prints "F j" as "1 января" (wp_maybe_decline_date()).
     */
    protected static function dayFirst($format)
    {
        if (!DateStrings::declinesMonths()) {
            return $format;
        }

        return preg_replace('/(?<!\\\\)F ([dj])S?/', '$1 F', $format);
    }

    protected static function abbreviateMonth($format)
    {
        return preg_replace_callback('/\\\\.|F/s', function ($match) {
            return $match[0] === 'F' ? 'M' : $match[0];
        }, $format);
    }

    /**
     * @param string $format PHP date format
     * @return string '' without a day, which a compact date needs
     */
    protected static function mediumFormat($format)
    {
        if (!preg_match('/[dj]/', preg_replace('/\\\\./su', '', $format))) {
            return '';
        }

        return static::abbreviateMonth(static::dropTokens($format, 'lD', false));
    }

    /**
     * Remove tokens with their brackets or separators. A year also takes the text
     * right after it ("Y年"), a word before it at the end ("\d\e Y") and text before it at the start.
     */
    protected static function dropTokens($format, $tokens, $isYear)
    {
        $format = preg_replace('/\s*[(（]\s*[' . $tokens . ']\s*[)）]/u', '', $format);

        // Split into tokens (a letter) and literals (escaped characters, separators).
        preg_match_all('/(?:\\\\.|[^A-Za-z\\\\])+|[A-Za-z]/su', $format, $matches);
        $parts = $matches[0];
        $isLiteral = function ($index) use ($parts) {
            return isset($parts[$index]) && !preg_match('/^[A-Za-z]$/', $parts[$index]);
        };

        foreach ($parts as $index => $part) {
            if (strlen($part) !== 1 || strpos($tokens, $part) === false) {
                continue;
            }
            $parts[$index] = '';
            if ($isLiteral($index + 1)) {
                $parts[$index + 1] = $isYear ? '' : preg_replace('/^[\s,،.\/|·-]+/u', '', $parts[$index + 1]);
            }
            if ($isYear && $index === 1 && $isLiteral(0)) {
                // Text the format starts with, right before the year: "民國Y年".
                $parts[0] = '';
            } elseif ($isLiteral($index - 1) && implode('', array_slice($parts, $index + 1)) === '') {
                // The token came last: its separators go, and a word before the year ("\d\e Y").
                $before = $parts[$index - 1];
                if ($isYear) {
                    $before = preg_replace('/\s(?:\\\\.|[^\s\\\\])*\s*$/u', '', $before);
                }
                $parts[$index - 1] = preg_replace($isYear ? '/[\s,،.\/|·-]+$/u' : '/[\s,،\/|·-]+$/u', '', $before);
            }
        }

        return preg_replace('/^[\s,،]+|[\s,،]+$/u', '', implode('', $parts));
    }
}

<?php

declare(strict_types=1);

namespace Emporiqa\SyliusPlugin\Service;

final class PlainText
{
    /**
     * HTML without its tags. What stood in different blocks or cells stays
     * apart ("<li>20 h</li><li>5 ATM</li>" is two lines, not "20 h5 ATM").
     * A text without tags is returned as it is.
     */
    public static function fromHtml(string $html): string
    {
        if (strip_tags($html) === $html) {
            return $html;
        }

        $html = preg_replace([
            '#(?<=\S)<(?=/?(?:br|hr|p|div|h[1-6]|ul|ol|li|dl|dt|dd|table|tr|blockquote|pre|section)\b)#i',
            '#(?<=\S)<(?=/?t[dh]\b)#i',
        ], ["\n<", ' <'], $html) ?? $html;

        // "&lt;" and "&gt;" stay encoded: decoded, they would read as a tag again.
        $text = html_entity_decode(
            str_ireplace(['&lt;', '&gt;'], ['&amp;lt;', '&amp;gt;'], strip_tags($html)),
            \ENT_QUOTES | \ENT_HTML5,
            'UTF-8',
        );

        return trim($text);
    }
}

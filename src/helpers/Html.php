<?php
namespace verbb\hyper\helpers;

use craft\helpers\Html as CraftHtml;
use craft\helpers\HtmlPurifier;

class Html extends CraftHtml
{
    // Static Methods
    // =========================================================================

    public static function normalizeTagAttributes(array $attributes): array
    {
        $normalized = parent::normalizeTagAttributes($attributes);

        // `normalizeTagAttributes` won't handle `rel` attributes, which is valid to have merged
        foreach ($normalized as $name => $value) {
            if ($name === 'rel') {
                $normalized[$name] = static::explodeClass($value);
            }
        }

        return $normalized;
    }

    /**
     * Makes stored link text safe to output as HTML.
     *
     * Link text is author content, but some sites use simple inline formatting in it, so a short list of inline
     * tags is kept and everything else is removed or escaped. Plain text skips the purifier, and existing
     * entities such as `&nbsp;` aren't double-encoded.
     */
    public static function encodeLinkText(?string $text): string
    {
        $text = (string)$text;

        if (!str_contains($text, '<')) {
            return static::encode($text, false);
        }

        // Passed as an array so the allowed list is set before Craft adds its HTML5 definitions.
        // No definition ID is set, because Craft edits the raw definition and HTML Purifier
        // refuses to cache that. `i[class]` keeps icon-font icons such as `<i class="fa …">`.
        return HtmlPurifier::process($text, [
            'HTML.Allowed' => 'b,strong,i[class],em,u,small,sub,sup,br,span[class]',
        ]);
    }
}

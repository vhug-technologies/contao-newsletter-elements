<?php

declare(strict_types=1);

namespace VHUG\NewsletterElementsBundle\Rendering;

/**
 * Static checks of a finished mail. The warnings are shown in the preview.
 */
class MailLinter
{
    /**
     * @param list<string> $skipped_svgs File names of the SVG images that were left out of the mail
     *
     * @return list<array{string, string}> Translation key (MSC.*) and its argument
     */
    public function check(string $html, array $skipped_svgs = []): array
    {
        $warnings = [];

        foreach ($skipped_svgs as $file) {
            $warnings[] = ['nlWarnSvg', $file];
        }

        if (preg_match('/<(script|picture|video|form|iframe)\b/i', $html, $match)) {
            $warnings[] = ['nlWarnElement', $match[1]];
        }

        if (\strlen($html) > 90 * 1024) {
            $warnings[] = ['nlWarnSize', ''];
        }

        preg_match_all('/<img\b[^>]*>/i', $html, $images);

        foreach ($images[0] as $img) {
            preg_match('/\ssrc="([^"]*)"/i', $img, $src);
            $source = $src[1] ?? '';

            if (!str_contains($img, ' alt="') || str_contains($img, ' alt=""')) {
                $warnings[] = ['nlWarnAlt', basename($source)];
            }

            if (!str_starts_with($source, 'https://')) {
                $warnings[] = ['nlWarnSource', $source];
            }

            if (preg_match('/\.(svg|webp|avif)(\?|$)/i', $source)) {
                $warnings[] = ['nlWarnFormat', basename($source)];
            }
        }

        preg_match_all('/<a\b[^>]*\shref="([^"]*)"/i', $html, $links);

        foreach ($links[1] as $href) {
            if (!preg_match('@^(https?:|mailto:|tel:|#)@i', $href)) {
                $warnings[] = ['nlWarnLink', $href];
            }
        }

        return array_values(array_unique($warnings, SORT_REGULAR));
    }
}

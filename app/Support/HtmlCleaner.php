<?php

namespace App\Support;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

class HtmlCleaner
{
    public static function clean(string $html): string
    {
        $config = (new HtmlSanitizerConfig())
            ->allowSafeElements()                       // p, strong, em, ul, li, a, img, blockquote, dll. (tanpa script/iframe/form)
            ->allowLinkSchemes(['https', 'http', 'mailto'])   // blok javascript:, data:
            ->allowMediaSchemes(['https', 'http'])
            ->allowRelativeLinks(false)
            ->allowRelativeMedias(true)                 // gambar hasil upload: /storage/media/xxx.jpg
            ->forceAttribute('a', 'rel', 'noopener noreferrer nofollow')
            ->forceAttribute('a', 'target', '_blank');

        return (new HtmlSanitizer($config))->sanitize($html);
    }
}
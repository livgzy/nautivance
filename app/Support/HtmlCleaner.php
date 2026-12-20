<?php

namespace App\Support;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

class HtmlCleaner
{
    public static function clean(string $html): string
    {
        $config = (new HtmlSanitizerConfig())
            ->allowSafeElements()
            ->allowLinkSchemes(['https', 'http', 'mailto'])
            ->allowMediaSchemes(['https', 'http'])
            ->allowRelativeLinks(false)
            ->allowRelativeMedias(true)                
            ->allowAttribute('class', ['p', 'h2', 'h3', 'h4', 'span', 'li', 'ul', 'ol', 'blockquote', 'strong', 'em', 'u', 's', 'sub', 'sup', 'code', 'pre', 'td', 'th', 'a'])
            ->allowAttribute('style', ['span', 'strong', 'em', 'u', 's', 'sub', 'sup', 'code', 'a'])
            ->withAttributeSanitizer(new QuillClassSanitizer())
            ->forceAttribute('a', 'rel', 'noopener noreferrer nofollow')
            ->forceAttribute('a', 'target', '_blank');

        return (new HtmlSanitizer($config))->sanitize($html);
    }
}
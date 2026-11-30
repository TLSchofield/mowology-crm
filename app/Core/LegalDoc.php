<?php
declare(strict_types=1);

/**
 * app/Core/LegalDoc.php — the Ittai terms and privacy texts as data for the phone app (2026-11-29).
 * Reads the one copy the websites show (public/includes/legal/ittai-*-body.php) and turns its <section>/<h2>/<p>/<li>
 * into {heading, blocks[{type:p|li, text}]}, so the app and the sites can never disagree. Tags are dropped; text is plain.
 */
final class LegalDoc
{
    /** @return array{title:string,version:string,effective:string,sections:list<array{heading:string,blocks:list<array{type:string,text:string}>}>} */
    public static function fromHtml(string $html, string $title, string $version, string $effective): array
    {
        $sections = [];
        $dom = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        foreach ((new DOMXPath($dom))->query('//section') as $sec) {
            $heading = '';
            $blocks = [];
            foreach ($sec->getElementsByTagName('*') as $el) {
                $tag = strtolower($el->nodeName);
                $text = trim(preg_replace('/\s+/u', ' ', $el->textContent) ?? '');
                if ($text === '') continue;
                if ($tag === 'h2' || $tag === 'h3') { if ($heading === '') $heading = $text; else $blocks[] = ['type' => 'p', 'text' => $text]; }
                elseif ($tag === 'p') $blocks[] = ['type' => 'p', 'text' => $text];
                elseif ($tag === 'li') $blocks[] = ['type' => 'li', 'text' => $text];
            }
            if ($heading !== '' || $blocks) $sections[] = ['heading' => $heading, 'blocks' => $blocks];
        }
        return ['title' => $title, 'version' => $version, 'effective' => $effective, 'sections' => $sections];
    }
}

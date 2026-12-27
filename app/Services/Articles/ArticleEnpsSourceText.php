<?php

namespace App\Services\Articles;

use App\Models\Article;
use App\Services\Enps\EnpsBasicContent;
use App\Services\Playlists\PlaylistSourceStorage;

class ArticleEnpsSourceText
{
    public function __construct(private readonly PlaylistSourceStorage $storage) {}

    /** Return the original segments in rundown order, without editorial cleanup. */
    public function forArticle(Article $article): array
    {
        $playlist = $article->playlist;
        if ($playlist && $playlist->source_type !== 'enps') {
            return array_map(fn ($section) => [
                'slug' => $section['slug'] ?? $section['type'] ?? '',
                'text' => implode("\n\n", array_map(fn ($p) => html_entity_decode(strip_tags($p), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $section['paragraphs'] ?? [])),
                'source' => 'local',
            ], $article->content_sections ?: [['type' => 'INTRO', 'paragraphs' => [$article->intro ?? '']]]);
        }
        abort_unless($playlist && $playlist->source_type === 'enps' && $this->storage->exists($playlist), 404);
        $snapshot = json_decode($this->storage->contents($playlist), true, 512, JSON_THROW_ON_ERROR);
        $scripts = $snapshot['CollectionScripts'] ?? [];
        usort($scripts, fn ($a, $b) => (int) ($a['ScriptOrder'] ?? 0) <=> (int) ($b['ScriptOrder'] ?? 0));
        $scripts = array_values(array_filter($scripts, fn ($s) => is_string($s['RecordPointer']['ListData']['Title'] ?? null)
            && trim($s['RecordPointer']['ListData']['Title']) !== ''));
        $slugs = array_values(array_filter(explode('||', (string) $article->slugs), fn ($s) => $s !== ''));
        abort_if($slugs === [], 404);

        // Repeated stories can have identical slugs. Match their occurrence in playlist order.
        $ordinal = $playlist->articles()->where('slugs', $article->slugs)
            ->where(function ($query) use ($article) {
                $query->where('playlist_order', '<', $article->playlist_order)
                    ->orWhere(function ($q) use ($article) {
                        $q->where('playlist_order', $article->playlist_order)->where('id', '<', $article->id);
                    });
            })->count();
        $matches = [];
        foreach ($scripts as $index => $script) {
            $candidate = array_map(fn ($s) => trim($s['RecordPointer']['ListData']['Title']), array_slice($scripts, $index, count($slugs)));
            if ($candidate === $slugs) {
                $matches[] = array_slice($scripts, $index, count($slugs));
            }
        }
        abort_unless(isset($matches[$ordinal]), 404, 'Sursa nu mai corespunde articolului. ReÃ®mprospÄƒteazÄƒ playlistul.');

        return array_map(function ($script) {
            $data = $script['RecordPointer']['ListData'];
            $full = $this->displayText($script['BasicContent'] ?? []);
            $hasFull = trim($full) !== '';
            return [
                'slug' => $data['Title'],
                'text' => $hasFull ? $full : (is_string($data['BeginText'] ?? null) ? html_entity_decode(strip_tags(preg_replace('/<br\s*\/?\s*>|<\/p>/iu', "\n", $data['BeginText'])), ENT_QUOTES | ENT_HTML5, 'UTF-8') : ''),
                'source' => $hasFull ? 'basic' : 'rundown',
            ];
        }, $matches[$ordinal]);
    }

    /** Extract editorial text without embedded MOS commands or metadata. */
    private function displayText(array $content): string
    {
        $html = '';
        foreach ($content['ObjectProperties'] ?? [] as $property) {
            if (is_array($property) && strcasecmp((string) ($property['FieldName'] ?? ''), 'Text') === 0
                && is_string($property['FieldValue'] ?? null)) {
                $html = $property['FieldValue'];
                break;
            }
        }
        if (! preg_match('/<[a-z][^>]*>/i', $html)) {
            return $html;
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new \DOMDocument;
            if (! $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET)) {
                return EnpsBasicContent::editorialText($content);
            }
            $read = function (\DOMNode $node) use (&$read): string {
                if ($node->nodeType === XML_TEXT_NODE) {
                    return $node->nodeValue;
                }
                if (! $node instanceof \DOMElement) {
                    return '';
                }
                $tag = strtolower($node->tagName);
                if (in_array($tag, ['head', 'script', 'style', 'template'], true)) {
                    return '';
                }
                if (preg_match('/(?:^|\s)(?:MOS-\S+|MOSInfo|MOSDetails|ProductionCommand\S*)(?:\s|$)/i', $node->getAttribute('class'))) {
                    return '';
                }
                if ($tag === 'br') {
                    return "\n";
                }
                $text = '';
                foreach ($node->childNodes as $child) {
                    $text .= $read($child);
                }
                return in_array($tag, ['div', 'p', 'li', 'tr', 'h1', 'h2', 'h3'], true) ? "\n".$text."\n" : $text;
            };
            return trim(str_replace("\u{00A0}", ' ', $read($document->getElementsByTagName('body')->item(0) ?? $document->documentElement)));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}

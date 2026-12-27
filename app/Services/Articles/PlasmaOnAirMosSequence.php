<?php

namespace App\Services\Articles;

/** Project the article workspace sequence for the read-only OnAir snapshot. */
class PlasmaOnAirMosSequence
{
    public function items(array $article): array
    {
        $rows = $this->rows($article);
        return array_map(fn ($row, $i) => [...$row['item'], 'order' => $i], $rows, array_keys($rows));
    }

    /** Map workspace sequence keys to the same IDs exposed in the OnAir snapshot. */
    public function identities(array $article): array
    {
        $identities = [];
        foreach ($this->rows($article) as $row) {
            if ($row['key'] !== null) $identities[$row['key']] = $row['item']['id'];
        }
        return $identities;
    }

    private function rows(array $article): array
    {
        $objects = $article['mos_objects'] ?? [];
        $timeline = $article['mos_timeline'] ?? null;
        $rows = [];
        $occurrences = [];
        $represented = [];
        $byKey = [];
        foreach ($objects as $object) {
            if (is_string($object['objectKey'] ?? null)) $byKey[$object['objectKey']] = $object;
        }
        $append = function (array $object, string $snippet = '', bool $recoveredFromVox = false) use (&$rows, &$occurrences, &$represented) {
            $key = (string) (($object['objectKey'] ?? null) ?: ($object['commandId'] ?? ''));
            if ($key === '' || empty($object['slug']) || $this->isVox($object)) return;
            $occurrences[$key] = ($occurrences[$key] ?? 0) + 1;
            $represented[$key] = true;
            foreach ($object['memberObjectKeys'] ?? [] as $member) $represented[$member] = true;
            $fields = [];
            foreach ($object['editableObjects'] ?? [] as $field) {
                if (is_string($field['name'] ?? null) && is_string($field['value'] ?? null)) $fields[$field['name']] = $field['value'];
            }
            $rows[] = ['key' => 'mos:'.$this->encodeKey($key).':'.$occurrences[$key], 'object' => $object, 'recoveredFromVox' => $recoveredFromVox,
                'item' => ['id' => $key.'-'.$occurrences[$key], 'kind' => 'graphic', 'template' => $object['slug'],
                    'values' => (object) $fields, 'snippet' => $snippet]];
        };
        if (is_array($timeline)) {
            foreach ($timeline as $entry) {
                if (($entry['kind'] ?? null) === 'vox') {
                    $rows[] = ['key' => null, 'item' => ['id' => 'vox:'.($entry['sourceLine'] ?? count($rows)),
                        'kind' => 'vox', 'template' => 'VOX', 'values' => (object) [],
                        'count' => $entry['count'] ?? null, 'snippet' => '']];
                } elseif (is_array($entry['object'] ?? null)) {
                    $object = $entry['object'];
                    $object = $byKey[$object['objectKey'] ?? ''] ?? $object;
                    $append($object, (string) ($entry['snippet'] ?? ''), (bool) ($entry['recoveredFromVox'] ?? false));
                }
            }
            // Match the workspace: supplement unrepresented empty templates only.
            foreach ($objects as $object) {
                $key = (string) (($object['objectKey'] ?? null) ?: ($object['commandId'] ?? ''));
                $hasValues = array_filter($object['editableObjects'] ?? [], fn ($field) => trim($field['value'] ?? '') !== '') !== [];
                if (! $hasValues && ! isset($represented[$key]) && ! array_intersect($object['memberObjectKeys'] ?? [], array_keys($represented))) $append($object);
            }
        } else {
            foreach ($objects as $object) $append($object);
        }

        // Saved ordering moves graphics through graphic slots; VOX stays anchored.
        $byOrderKey = [];
        foreach ($rows as $row) if ($row['key'] !== null) $byOrderKey[$row['key']] = $row;
        $ordered = [];
        foreach ($article['mos_sequence_order'] ?? [] as $key) {
            if (! isset($byOrderKey[$key])) continue;
            if (($byOrderKey[$key]['recoveredFromVox'] ?? false) && ! array_key_exists($key, $article['mos_sequence_zones'] ?? [])) continue;
            $ordered[] = $byOrderKey[$key];
            unset($byOrderKey[$key]);
        }
        // Saved orders can predate newly located graphics. Insert those
        // before their next saved neighbour in the automatic sequence.
        $before = [];
        $trailing = [];
        $nextSaved = null;
        $savedKeys = array_fill_keys(array_column($ordered, 'key'), true);
        foreach (array_reverse($rows) as $row) {
            if ($row['key'] === null) continue;
            if (isset($savedKeys[$row['key']])) {
                $nextSaved = $row['key'];
            } elseif ($nextSaved === null) {
                array_unshift($trailing, $row);
            } else {
                $before[$nextSaved] ??= [];
                array_unshift($before[$nextSaved], $row);
            }
        }
        $merged = [];
        foreach ($ordered as $row) {
            array_push($merged, ...($before[$row['key']] ?? []));
            $merged[] = $row;
        }
        $ordered = [...$merged, ...$trailing];
        $index = 0;
        foreach ($rows as &$row) if ($row['key'] !== null) $row = $ordered[$index++];
        unset($row);

        // The Plasma workspace places its first title at the top.
        foreach ($objects as $object) {
            if ($this->isVox($object) || preg_match('/(?:^|[_-])(?:Nume|Name)(?:[_-]|$)/i', $object['slug'] ?? '')) continue;
            $title = array_filter($object['editableObjects'] ?? [], fn ($field) =>
                (($field['role'] ?? '') === 'title' || strtolower(trim($field['name'] ?? '')) === 'titlu') && trim($field['value'] ?? '') !== '');
            if (! $title) continue;
            $key = (string) (($object['objectKey'] ?? null) ?: ($object['commandId'] ?? ''));
            foreach ($rows as $i => $row) {
                if (! isset($row['object'])) continue;
                $candidate = $row['object'];
                if (in_array($key, [$candidate['objectKey'] ?? '', $candidate['commandId'] ?? '', ...($candidate['memberObjectKeys'] ?? [])], true)) {
                    array_unshift($rows, array_splice($rows, $i, 1)[0]);
                    break;
                }
            }
            break;
        }
        return $rows;
    }

    private function isVox(array $object): bool
    {
        return (bool) preg_match('/^(?:\d+[_-])?VOX(?:[_-]|$)/i', $object['slug'] ?? '');
    }

    private function encodeKey(string $key): string
    {
        return str_replace(['%21', '%27', '%28', '%29', '%2A'], ['!', "'", '(', ')', '*'], rawurlencode($key));
    }
}

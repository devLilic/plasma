<?php

namespace Tests\Unit;

use App\Services\Articles\PlasmaOnAirMosSequence;
use PHPUnit\Framework\TestCase;

class PlasmaOnAirMosSequenceTest extends TestCase
{
    public function test_recovered_graphics_use_text_positions_unless_explicitly_moved(): void
    {
        $objects = array_map(fn ($key) => ['objectKey' => $key, 'slug' => '02_Nume',
            'editableObjects' => [['name' => 'Titlu', 'value' => $key]]], ['a', 'b', 'c']);
        $article = [
            'mos_objects' => $objects,
            'mos_timeline' => [
                ['kind' => 'vox', 'sourceLine' => 1, 'count' => 2],
                ['kind' => 'mos', 'object' => $objects[0], 'recoveredFromVox' => true],
                ['kind' => 'mos', 'object' => $objects[1]],
                ['kind' => 'mos', 'object' => $objects[2], 'recoveredFromVox' => true],
            ],
            'mos_sequence_order' => ['mos:b:1', 'mos:a:1', 'mos:c:1'],
        ];
        $sequence = new PlasmaOnAirMosSequence;
        $this->assertSame(['vox:1', 'a-1', 'b-1', 'c-1'], array_column($sequence->items($article), 'id'));
        $article['mos_sequence_zones'] = ['mos:a:1' => 'before'];
        $this->assertSame(['vox:1', 'b-1', 'a-1', 'c-1'], array_column($sequence->items($article), 'id'));
    }

    public function test_workspace_keys_and_onair_items_share_source_identities(): void
    {
        $object = ['objectKey' => 'a:ș', 'slug' => 'Titlu', 'editableObjects' => [['name' => 'Titlu', 'value' => 'Text']]];
        $article = ['mos_objects' => [$object], 'mos_timeline' => [
            ['kind' => 'mos', 'object' => $object],
            ['kind' => 'vox', 'sourceLine' => 2, 'count' => 1],
            ['kind' => 'mos', 'object' => $object],
        ]];
        $sequence = new PlasmaOnAirMosSequence;
        $items = $sequence->items($article);
        $this->assertSame(['mos:a%3A%C8%99:1' => 'a:ș-1', 'mos:a%3A%C8%99:2' => 'a:ș-2'], $sequence->identities($article));
        $this->assertSame($items[0]['id'], $sequence->identities($article)['mos:a%3A%C8%99:1']);
        $this->assertSame($items[2]['id'], $sequence->identities($article)['mos:a%3A%C8%99:2']);
    }

    public function test_preserves_workspace_order_vox_and_speech_snippets(): void
    {
        $title = ['objectKey' => 'title', 'slug' => '01_Titlu', 'editableObjects' => [['name' => 'Titlu', 'role' => 'title', 'value' => 'Titlu']]];
        $name = ['objectKey' => 'name', 'slug' => '02_Nume', 'editableObjects' => [['name' => 'Nume', 'value' => 'Ana']]];
        $location = ['objectKey' => 'location', 'slug' => '03_Locatie', 'editableObjects' => [['name' => 'Locatie', 'value' => 'Chișinău']]];
        $items = (new PlasmaOnAirMosSequence)->items([
            'mos_objects' => [$title, $name, $location],
            'mos_timeline' => [
                ['kind' => 'mos', 'object' => $title, 'snippet' => ''],
                ['kind' => 'vox', 'sourceLine' => 4, 'count' => 2],
                ['kind' => 'mos', 'object' => $name, 'snippet' => 'Primele șapte cuvinte ale acestei declarații aici'],
                ['kind' => 'mos', 'object' => $location, 'snippet' => ''],
            ],
            'mos_sequence_order' => ['mos:title:1', 'mos:location:1', 'mos:name:1'],
        ]);
        $this->assertSame(['01_Titlu', 'VOX', '03_Locatie', '02_Nume'], array_column($items, 'template'));
        $this->assertSame(['graphic', 'vox', 'graphic', 'graphic'], array_column($items, 'kind'));
        $this->assertSame(2, $items[1]['count']);
        $this->assertSame('Primele șapte cuvinte ale acestei declarații aici', $items[3]['snippet']);
        $this->assertSame([0, 1, 2, 3], array_column($items, 'order'));
    }
}

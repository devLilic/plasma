<?php

namespace Tests\Unit;

use App\Services\Articles\ArticleEnpsSourceText;
use Tests\TestCase;

class ArticleEnpsSourceTextTest extends TestCase
{
    public function test_mos_reference_is_omitted_without_losing_surrounding_text(): void
    {
        $service = app(ArticleEnpsSourceText::class);
        $method = new \ReflectionMethod($service, 'displayText');
        $text = $method->invoke($service, ['ObjectProperties' => [[
            'FieldName' => 'Text',
            'FieldValue' => '<p>Before <span class="MOS-TVRMCG" id="abc"></span> after</p>',
        ]]]);
        $this->assertStringContainsString('Before  after', $text);
        $this->assertStringNotContainsString('abc', $text);
    }
}

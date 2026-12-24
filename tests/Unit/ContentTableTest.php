<?php

namespace Tests\Unit;

use App\Cms\Support\HtmlSanitizer;
use Tests\TestCase;

class ContentTableTest extends TestCase
{
    public function test_editor_preserves_table_captions_and_header_associations(): void
    {
        $html = '<table><caption onclick="bad()">Vacancies</caption>'
            .'<thead><tr><th scope="col" colspan="2">Engineering</th></tr></thead>'
            .'<tbody><tr><th scope="row">Mechanical</th><td>24</td></tr></tbody></table>';

        $this->assertSame(str_replace(' onclick="bad()"', '', $html), app(HtmlSanitizer::class)->clean($html));
    }
}

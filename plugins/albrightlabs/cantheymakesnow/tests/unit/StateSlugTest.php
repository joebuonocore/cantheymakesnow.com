<?php

use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

// The model only needs October's base Model class here, not the app.
if (!class_exists('Model')) {
    class_alias(\October\Rain\Database\Model::class, 'Model');
}
require_once __DIR__ . '/../../classes/WeatherService.php';
require_once __DIR__ . '/../../models/Resort.php';

class StateSlugTest extends TestCase
{
    public function testStateSlugsRoundTrip()
    {
        $this->assertSame('vermont', Resort::stateSlug('VT'));
        $this->assertSame('new-york', Resort::stateSlug('NY'));
        $this->assertSame('NY', Resort::stateCodeForSlug('new-york'));
        $this->assertSame('WV', Resort::stateCodeForSlug('west-virginia'));
        $this->assertNull(Resort::stateCodeForSlug('killington-resort'));
        foreach (array_keys(Resort::SUBDIVISION_NAMES) as $code) {
            $this->assertSame($code, Resort::stateCodeForSlug(Resort::stateSlug($code)));
            $this->assertMatchesRegularExpression('/^[a-z0-9]+(-[a-z0-9]+)*$/', Resort::stateSlug($code), 'Plain letters in every address');
        }
    }

    public function testNoSeededResortUsesAStateSlug()
    {
        $slugs = array_column(array_merge(...array_map(fn ($f) => json_decode(file_get_contents($f), true), glob(__DIR__ . '/../../updates/seeds/resorts*.json'))), 'slug');
        $states = array_map([Resort::class, 'stateSlug'], array_keys(Resort::SUBDIVISION_NAMES));
        $this->assertSame(count($slugs), count(array_unique($slugs)), 'No slug is used twice across the seed files');

        $this->assertNotEmpty($slugs);
        $this->assertSame([], array_values(array_intersect($slugs, $states)));
    }
}

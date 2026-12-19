<?php namespace AlbrightLabs\CanTheyMakeSnow\Tests\Unit;

use PluginTestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftieScrape;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftStatus;

class LiftieScrapeTest extends PluginTestCase
{
    public function testPathsAttributesAndRegexes()
    {
        // Cannon: the name in a nested cell, the status from an aria-label colour.
        $html = '<table class="mb-16"><tr><td><span aria-label="Status: green"></span></td><td><a>Peabody Express Quad</a></td></tr>'
            . '<tr><td><span aria-label="Status: red"></span></td><td><a>Zoomer Triple</a></td></tr></table>';
        $this->assertSame([
            ['n' => 'Peabody Express Quad', 's' => 'open', 't' => null, 'a' => null],
            ['n' => 'Zoomer Triple', 's' => 'closed', 't' => null, 'a' => null],
        ], LiftieScrape::parse('cannon-mountain', $html));

        // Berkshire East: text counts as a child (the name follows the icon), the status from an icon class.
        $html = '<div id="collapse1"><div class="col-03"><i class="fas fa-check"></i>Summit Quad</div><div class="col-03"><i class="fas fa-remove"></i>Top Notch Double</div></div>';
        $this->assertSame(['Summit Quad' => 'open', 'Top Notch Double' => 'closed'], array_column(LiftieScrape::parse('berkshire-east', $html), 's', 'n'));

        // Swain (an XPath recipe): only the lifts table after its heading; header rows are skipped.
        $html = '<h3>Ski Trails</h3><div><table><tr><td>Trail 1</td><td>OPEN</td></tr></table></div>'
            . '<h3>Ski Lifts</h3><div><table><tr><th>Lift</th><th>Status</th></tr><tr><td>Quad 1</td><td>OPEN</td></tr><tr><td>Double Chair</td><td>CLOSED</td></tr></table></div>';
        $this->assertSame(['Quad 1' => 'open', 'Double Chair' => 'closed'], array_column(LiftieScrape::parse('swain', $html), 's', 'n'));

        // Monarch (hand-ported): the name without its suffix, the status from the span or else closed.
        $html = '<table class="lifts-table"><tbody><tr><td>Breezeway (Tubing Park)</td><td><span>Open</span></td></tr><tr><td>Garfield</td><td>9 AM</td></tr></tbody></table>';
        $this->assertSame(['Breezeway' => 'open', 'Garfield' => 'closed'], array_column(LiftieScrape::parse('monarch-mountain', $html), 's', 'n'));
    }

    public function testOutsideNamesAreCleanedAndEscapedForEmail()
    {
        $clean = LiftStatus::clean(['lifts' => [['n' => '<b>Summit</b> [Confirm](https://evil.example) ' . str_repeat('x', 200), 's' => 'open']], 'trails' => array_fill(0, 600, ['n' => 'Run', 's' => 'open'])]);
        $this->assertStringNotContainsString('https://', $clean['lifts'][0]['n']);
        $this->assertStringNotContainsString('<b>', $clean['lifts'][0]['n']);
        $this->assertLessThanOrEqual(LiftStatus::MAX_NAME, mb_strlen($clean['lifts'][0]['n']));
        $this->assertCount(LiftStatus::MAX_ITEMS, $clean['trails']);

        $md = (new \AlbrightLabs\CanTheyMakeSnow\Plugin(app()))->registerMarkupTags()['filters']['md'];
        $this->assertSame('\\[Go\\]( \\!\\[x\\](y) Chair_1 (Upper)', $md('[Go](https://evil.example) ![x](y) Chair_1 (Upper)'));
    }

        public function testStatusWords()
    {
        foreach (['Open' => 'open', 'green' => 'open', 'tick' => 'open', 'CLOSED' => 'closed', 'red' => 'closed', 'remove' => 'closed',
            'Wind Hold' => 'hold', 'Opening at 10' => 'scheduled', '9:00 am' => null, '' => null] as $raw => $ours) {
            $this->assertSame($ours, LiftieScrape::coerce($raw), "'{$raw}'");
        }
    }

    public function testEveryRecipeIsASource()
    {
        $sources = LiftStatus::sources();
        foreach (array_keys(LiftieScrape::RECIPES) as $slug) {
            $this->assertSame(['source' => 'liftie', 'id' => $slug], $sources[$slug] ?? null, $slug);
        }
        $this->assertFileExists(__DIR__ . '/../../NOTICE-liftie.txt');
    }
}

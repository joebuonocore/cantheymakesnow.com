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

    private function read(string $slug, string $html, string $now = '2026-12-27 12:00'): array
    {
        $s = LiftieScrape::status($slug, $html, \Carbon\Carbon::parse($now, 'Asia/Tokyo'));
        return [array_column($s['lifts'], 's', 'n'), array_column($s['trails'], 's', 'n'), $s['reportedAt']];
    }

    public function testJapanesePagesLiftsAndRuns()
    {
        // Nozawa: circles and crosses; the walkway isn't a lift, dead rows in comments don't count,
        // and a page updated today has no time of its own.
        $html = '<h5>Latest update (date/time)：26/Dec/2026 09:23</h5><table class="table_course"><tr><th>No.</th><th>Corse</th><th>Status</th></tr><tr><td><img></td><td>YAMABIKO A<td class="lift_1">◯</td></tr>'
            . '<tr><td><img></td><td>SKYLINE<td class="lift_2">×</td></tr><tr><td><img></td><td>PARADISE<td class="lift_3">△</td></tr></table>'
            . '<h5>Latest update (date/time)：27/Dec/2026 08:39</h5><table class="tb_lift"><tr><th>No.</th><th>Lift name</th><th>Opening houres</th><th>Status</th></tr><tr><td>1</td><td>Nagasaka Gondola</td><td>8:30~15:30</td><td class="lift_1">○</td></tr>'
            . '<!-- <tr><td>9</td><td>Old Double</td><td></td><td>○</td></tr> --><tr><td>2</td><td>Hikage Gondola</td><td></td><td class="lift_2">×</td></tr><tr><td></td><td>Yu road</td><td></td><td>○</td></tr></table>';
        $this->assertSame([['Nagasaka Gondola' => 'open', 'Hikage Gondola' => 'closed'], ['YAMABIKO A' => 'open', 'SKYLINE' => 'closed', 'PARADISE' => 'open'], null], $this->read('nozawa-onsen', $html));
        // Not updated since yesterday morning: its own time, so the page shows it as old.
        $this->assertSame('2026-12-27 08:39', $this->read('nozawa-onsen', $html, '2026-12-28 09:00')[2]->setTimezone('Asia/Tokyo')->format('Y-m-d H:i'));

        // Tomamu: state classes; a run is open when its row is running.
        $html = '<div class="lift-name unkai is-running">雲海ゴンドラ</div><div class="lift-name tower is-tempstop">タワーエキスプレス</div><div class="lift-name powder is-schedule">パウダーエキスプレス</div><div class="lift-name nipo is-stopped">ニポチェア</div>'
            . '<div class="course-condition-item flex is-running" data-course="course01"><div>1</div><div>グローリー</div><div>圧雪</div></div><div class="course-condition-item flex" data-course="course02"><div>2</div><div>シルバーベル</div><div></div></div>'
            . '<div class="course-condition-item flex close"><div>P</div><div>キッカー</div></div>';
        $this->assertSame([['雲海ゴンドラ' => 'open', 'タワーエキスプレス' => 'hold', 'パウダーエキスプレス' => 'scheduled', 'ニポチェア' => 'closed'], ['グローリー' => 'open', 'シルバーベル' => 'closed'], null], $this->read('tomamu', $html));

        // Teine: its English words; "Stand-by" is getting ready, "Temporally Suspended" a hold.
        $li = fn (string $n, string $s, string $c = '') => "<li class=\"list-label__item {$c}\"><p class=\"list-label__title\">{$n}</p>" . ($c ? '' : '<p class="list-label__text">9:00</p>') . "<p class=\"list-label__status\">{$s}</p></li>";
        $html = '<div id="LiftTab"><ul>' . $li('Summit Express', 'Operating') . $li('PARADISE', 'Stand-by') . $li('EIGHT gondola', 'Temporally Suspended') . $li('SHIRAKABA', 'Suspended') . $li('Snow Escalater', 'Operating') . '</ul></div>'
            . '<div id="CourseTab"><ul>' . $li('City View Cruise', 'Open', 'list-label__item--zone') . $li('KITAKABE', 'Partially Open', 'list-label__item--zone') . $li('NATURAL', 'Closed', 'list-label__item--zone') . '</ul></div>';
        $this->assertSame([['Summit Express' => 'open', 'PARADISE' => 'scheduled', 'EIGHT gondola' => 'hold', 'SHIRAKABA' => 'closed'], ['City View Cruise' => 'open', 'KITAKABE' => 'open', 'NATURAL' => 'closed'], null], $this->read('sapporo-teine', $html));

        // Kusatsu: status classes, without the zip line and the children's park.
        $li = fn (string $n, string $c) => "<li class=\"top-gelande-status_item\"><span class=\"top-gelande-status_name\">{$n}</span><span class=\"top-gelande-status_status is-{$c}\">x</span></li>";
        $html = '<div class="lift-body"><ul>' . $li('天狗山高速クワッド', 'close') . $li('パルスゴンドラ天狗', 'open') . $li('BanZipTENGU', 'open') . '</ul></div><div class="course-body"><ul>' . $li('かもしかコース', 'suspend') . '</ul></div><div class="gelande-body"><ul>' . $li('ファミリーゲレンデ', 'open') . $li('キッズパーク', 'open') . '</ul></div>';
        $this->assertSame([['天狗山高速クワッド' => 'closed', 'パルスゴンドラ天狗' => 'open'], ['かもしかコース' => 'hold', 'ファミリーゲレンデ' => 'open'], null], $this->read('kusatsu-onsen', $html));

        // Marunuma: today's column, not tomorrow's; a triangle holds a lift; runs keep their rating.
        $html = '<table><tr><th>リフト名</th><th>本日の営業</th><th>明日の営業</th><th>備考</th></tr><tr><th>中央ペアリフト</th><td>◯</td><td>×</td><td></td></tr><tr><th>第1ペアリフト</th><td>△</td><td>◯</td><td></td></tr></table>'
            . '<table><tr><th>コース名</th><th>コースランク</th><th>本日の営業</th><th>明日の営業</th><th>備考</th></tr><tr><th>しらねA</th><td>中級</td><td>×</td><td>◯</td><td>営業前</td></tr></table>';
        $this->assertSame([['中央ペアリフト' => 'open', '第1ペアリフト' => 'hold'], ['しらねA' => 'closed'], null], $this->read('marunuma-kogen', $html));
        $this->assertSame('intermediate', LiftieScrape::status('marunuma-kogen', $html)['trails'][0]['d']);
    }

    public function testTahoeDonnerReadsTheIconInTheLastCell()
    {
        // As on the page: a stray <p> around a commented-out column, and icons for the status.
        $icon = fn ($i) => "<i class=\"fa fa-{$i}\" aria-hidden=\"true\"></i>";
        $html = "<h2>LIFT STATUS</h2> <table><tr><th>Name</th><p><!-- <th>Type</th> --></p><th>Status</th></tr>
            <tr><td>Eagle Rock Chairlift</td><p><!-- <td>Fixed</td> --></p><td> {$icon('check-circle')} </td></tr>
            <tr><td>Snowbird Chairlift</td><p></p><td> {$icon('clock-o')} </td></tr>
            <tr><td>Magic Carpet</td><p></p><td> {$icon('times-circle')} </td></tr></table>
            <h2>TRAIL STATUS</h2> <table><tr><th>Name</th><th>Level</th><th>Groomed</th><th>Status</th></tr>
            <tr><td> Gully </td><td>{$icon('square')}&nbsp;Intermediate</td><td>{$icon('times-circle')}</td><td> {$icon('check-circle')} </td></tr></table>";
        $s = LiftieScrape::status('tahoe-donner', $html, \Carbon\Carbon::parse('2026-12-27 10:00', 'America/Los_Angeles'));
        $this->assertSame(['Eagle Rock Chairlift' => 'open', 'Snowbird Chairlift' => 'scheduled', 'Magic Carpet' => 'closed'], array_column($s['lifts'], 's', 'n'));
        // Open, not "closed" from the grooming column.
        $this->assertSame([['Gully', 'open', 'intermediate']], array_map(fn ($t) => [$t['n'], $t['s'], $t['d']], $s['trails']));
    }

    public function testTubingAndRidesAreNotLifts()
    {
        $lift = fn ($n) => ['name' => $n, 'status' => 'open', 'type' => 'carpet'];
        $s = \AlbrightLabs\CanTheyMakeSnow\Classes\LiftStatus::powdr(array_map($lift, ["Lion's Head", 'Tube Town - Tube Express Carpet', 'Lower Tubing Carpet', 'Planet Kids - Carousel']), []);
        $this->assertSame(["Lion's Head"], array_column($s['lifts'], 'n'));
    }

    public function testShigaAndRusutsuFeeds()
    {
        $item = fn (string $en, int $status, array $more = []) => ['name' => ['en' => $en, 'ja' => '名'], 'status' => $status] + $more;
        $s = LiftStatus::shiga([['name' => ['en' => 'GIANT SKI AREA'], 'lift' => [$item('Giant Pair', 1, ['is_show' => true]), $item('Old Lift', 1, ['is_show' => false]), $item('Gondola', 5)], 'course' => [$item('Giant Course', 2, ['lv' => '3']), $item('Easy Way', 6, ['lv' => '1'])]]]);
        $this->assertSame(['Giant Pair (Giant)' => 'open', 'Gondola (Giant)' => 'hold'], array_column($s['lifts'], 's', 'n'));
        $this->assertSame([['Giant Course', 'open', 'advanced'], ['Easy Way', 'closed', 'easy']], array_map(fn ($t) => [$t['n'], $t['s'], $t['d']], $s['trails']));

        $r = LiftStatus::rusutsu(['other' => ['update' => '1798369753'], 'lift' => [['nm' => '羊蹄ゴンドラ', 'stat' => '運行中'], ['nm' => 'イーストクワッド', 'stat' => '運行待ち'], ['nm' => 'タワー', 'stat' => '運休/本日営業終了']],
            'trail' => ['west' => [['nm' => 'ファミリーコース', 'stat' => 'オープン', 'lv' => '初級'], ['nm' => 'ダイナミック', 'stat' => '一部規制あり', 'lv' => '最上級']], 'parking' => [['nm' => '駐車場', 'stat' => 'オープン']]]]);
        $this->assertSame(['羊蹄ゴンドラ' => 'open', 'イーストクワッド' => 'scheduled', 'タワー' => 'closed'], array_column($r['lifts'], 's', 'n'));
        $this->assertSame([['ファミリーコース', 'open', 'easy'], ['ダイナミック', 'open', 'expert']], array_map(fn ($t) => [$t['n'], $t['s'], $t['d']], $r['trails']), 'The car park is no run');
        $this->assertSame('2026-12-27 11:09', $r['reportedAt']->format('Y-m-d H:i'));
    }

    public function testAustralianAndNewZealandReports()
    {
        $c = ['mountainInformation' => [['mountainId' => 'cardrona', 'liftStatuses' => ['sys' => ['id' => 'x'], 'firstTitle' => "McDougall's Chondola", 'firstStatus' => 'open', 'secondTitle' => 'T-Bar', 'secondStatus' => 'on hold', 'thirdTitle' => null]], ['mountainId' => 'treblecone', 'liftStatuses' => ['firstTitle' => 'Home Basin Express', 'firstStatus' => 'closed']]]];
        $this->assertSame(["McDougall's Chondola" => 'open', 'T-Bar' => 'hold'], array_column(LiftStatus::cardrona($c, 'cardrona')['lifts'], 's', 'n'));
        $this->assertSame(['Home Basin Express' => 'closed'], array_column(LiftStatus::cardrona($c, 'treblecone')['lifts'], 's', 'n'));

        $cell = fn (int $col, int $row, string $v) => "<div class=\"x dvmd_tm_tcell dvmd_tm_tdata dvmd_tm_col_{$col} dvmd_tm_row_{$row} y\"><p>{$v}</p></div>";
        $row = fn (int $r, array $v) => implode('', array_map(fn ($x, $i) => $cell($i, $r, $x), $v, array_keys($v)));
        $html = '<ul class="et_pb_tabs_controls"><li class="et_pb_tab_0 et_pb_tab_active"><a href="#">Kosciuszko Triple Chair</a></li><li class="et_pb_tab_1"><a href="#">Basin Poma</a></li></ul>'
            . '<h4>Lift Status: OPEN</h4>' . $row(0, ['Run', 'Rating', 'Groomed', 'Condition', 'Run Status']) . $row(1, ['Avalanche', '&#9899; Advanced', 'x', 'N/A', 'OPEN']) . '<h4>Lift Status: CLOSED</h4>' . $row(1, ['Easy Street', 'Beginner', 'x', 'N/A', 'CLOSED']);
        $s = LiftStatus::charlottePass($html);
        $this->assertSame(['Kosciuszko Triple Chair' => 'open', 'Basin Poma' => 'closed'], array_column($s['lifts'], 's', 'n'));
        $this->assertSame([['Avalanche', 'open', 'advanced', 'Kosciuszko Triple Chair'], ['Easy Street', 'closed', 'easy', 'Basin Poma']], array_map(fn ($t) => [$t['n'], $t['s'], $t['d'], $t['a']], $s['trails']));

        $lift = fn (string $n, string $s) => "<div class=\"p-3 lift--item\"><a></a><div class=\"grow\"><img src=\"icon-lifts-l.svg\"><span class=\"mx-3\">{$n}</span></div><div><span class=\"btn-status\">{$s}</span></div></div>";
        $this->assertSame(['Village' => 'open', 'Big D' => 'closed'], array_column(LiftieScrape::parse('mt-hotham', $lift('Village', 'Open') . $lift('Big D', 'Closed') . $lift('Big D Terrain Park', 'Open') . $lift('Charlies Trail', 'Open')), 's', 'n'));
        $grid = fn (string $n, string $s) => "<div class=\"grid lift-grid\"><div><div><h5>{$n}</h5><div>Note</div></div></div><div><div class=\"display-inline\">{$s}</div></div></div>";
        $this->assertSame(['Giant Chair' => 'open'], array_column(LiftieScrape::parse('turoa', '<div class="snow-report-column"><h6>Lifts</h6>' . $grid('Giant Chair', 'Open') . '</div><div class="snow-report-column"><h6>Eat</h6>' . $grid('Giant Café', 'Open') . '</div>'), 's', 'n'));
        $this->assertSame(['2027', '2026-27', '2026-27'], [LiftStatus::season(\Carbon\Carbon::parse('2027-06-12', 'Pacific/Auckland')), LiftStatus::season(\Carbon\Carbon::parse('2027-01-12', 'Asia/Tokyo')), LiftStatus::season(\Carbon\Carbon::parse('2026-12-12', 'America/Denver'))]);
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

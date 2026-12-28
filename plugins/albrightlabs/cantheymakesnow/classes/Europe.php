<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

/**
 * Austria, Switzerland, France and Italy: their states, cantons, departments and regions with
 * ski areas, by ISO 3166-2 code ("AT-7", "CH-VS", "FR-74"), which can't clash with the two-letter
 * codes of the other countries. Italy goes by region, with South Tyrol and Trentino apart, as
 * skiers know them. Names are the usual English ones, or the local name where there's none.
 * Resort::COUNTRY_SUBDIVISIONS and Resort::REGIONS are built from these.
 */
class Europe
{
    const COUNTRIES = ['AT', 'CH', 'FR', 'IT'];

    const AUSTRIA = [
        'AT-7' => 'Tyrol', 'AT-5' => 'Salzburg', 'AT-6' => 'Styria', 'AT-8' => 'Vorarlberg', 'AT-2' => 'Carinthia',
        'AT-4' => 'Upper Austria', 'AT-3' => 'Lower Austria',
    ];

    const SWITZERLAND = [
        'CH-VS' => 'Valais', 'CH-BE' => 'Bern', 'CH-GR' => 'Graubünden', 'CH-VD' => 'Vaud', 'CH-FR' => 'Fribourg', 'CH-NE' => 'Neuchâtel',
        'CH-JU' => 'Canton of Jura', 'CH-SO' => 'Solothurn', 'CH-BL' => 'Basel-Landschaft', 'CH-LU' => 'Lucerne', 'CH-OW' => 'Obwalden', 'CH-NW' => 'Nidwalden', 'CH-UR' => 'Uri',
        'CH-SZ' => 'Schwyz', 'CH-ZG' => 'Zug', 'CH-GL' => 'Glarus', 'CH-SG' => 'St. Gallen', 'CH-AR' => 'Appenzell Ausserrhoden',
        'CH-AI' => 'Appenzell Innerrhoden', 'CH-ZH' => 'Zurich', 'CH-TI' => 'Ticino',
    ];

    const FRENCH_ALPS = [
        'FR-73' => 'Savoie', 'FR-74' => 'Haute-Savoie', 'FR-05' => 'Hautes-Alpes', 'FR-38' => 'Isère', 'FR-04' => 'Alpes-de-Haute-Provence',
        'FR-06' => 'Alpes-Maritimes', 'FR-26' => 'Drôme', 'FR-84' => 'Vaucluse',
    ];
    const PYRENEES = [
        'FR-65' => 'Hautes-Pyrénées', 'FR-09' => 'Ariège', 'FR-66' => 'Pyrénées-Orientales', 'FR-31' => 'Haute-Garonne',
        'FR-64' => 'Pyrénées-Atlantiques', 'FR-11' => 'Aude',
    ];
    const JURA_VOSGES = [
        'FR-25' => 'Doubs', 'FR-39' => 'Jura', 'FR-01' => 'Ain', 'FR-88' => 'Vosges', 'FR-68' => 'Haut-Rhin', 'FR-67' => 'Bas-Rhin',
        'FR-90' => 'Territoire de Belfort', 'FR-70' => 'Haute-Saône',
    ];
    const MASSIF_CENTRAL = [
        'FR-63' => 'Puy-de-Dôme', 'FR-15' => 'Cantal', 'FR-48' => 'Lozère', 'FR-12' => 'Aveyron', 'FR-43' => 'Haute-Loire',
        'FR-42' => 'Loire', 'FR-07' => 'Ardèche', 'FR-30' => 'Gard',
    ];
    const CORSICA = ['FR-2B' => 'Haute-Corse'];
    const FRANCE = self::FRENCH_ALPS + self::PYRENEES + self::JURA_VOSGES + self::MASSIF_CENTRAL + self::CORSICA;

    const DOLOMITES = ['IT-BZ' => 'South Tyrol', 'IT-TN' => 'Trentino', 'IT-34' => 'Veneto', 'IT-36' => 'Friuli Venezia Giulia'];
    const WESTERN_ITALIAN_ALPS = ['IT-23' => 'Aosta Valley', 'IT-21' => 'Piedmont', 'IT-25' => 'Lombardy', 'IT-42' => 'Liguria'];
    const APENNINES = [
        'IT-45' => 'Emilia-Romagna', 'IT-52' => 'Tuscany', 'IT-57' => 'Marche', 'IT-62' => 'Lazio', 'IT-65' => 'Abruzzo',
        'IT-67' => 'Molise', 'IT-78' => 'Calabria', 'IT-82' => 'Sicily',
    ];
    const ITALY = self::DOLOMITES + self::WESTERN_ITALIAN_ALPS + self::APENNINES;

    const ALL = self::AUSTRIA + self::SWITZERLAND + self::FRANCE + self::ITALY;

    /** Two Juras: the French department keeps the plain address, the Swiss canton says it's one. */
    const SLUGS = ['CH-JU' => 'canton-of-jura'];

    /** Other names of a resort, in the valley's other language or as people say it: they open it, like its own. */
    const ALSO_KNOWN = [
        'laax' => ['Flims'],
        'les-2-alpes' => ['Les Deux Alpes'],
        'kronplatz' => ['Plan de Corones'],
        'val-gardena' => ['Gröden'],
        'alpe-di-siusi' => ['Seiser Alm'],
        '3-zinnen-dolomites' => ['Tre Cime', 'Drei Zinnen'],
        'carezza' => ['Karersee'],
        'val-senales' => ['Schnalstal'],
        'gsieser-tal' => ['Val Casies'],
        'val-di-funes' => ['Villnöss'],
        'breuil-cervinia' => ['Cervinia'],
        'zermatt' => ['Matterhorn'],
    ];

    /** Its villages: typed, they suggest the resort, but a village's own name still gets that place's forecast. */
    const VILLAGES = [
        'laax' => ['Falera'],
        'val-gardena' => ['Selva', 'Ortisei', 'St. Ulrich', 'Wolkenstein'],
        'alta-badia' => ['Corvara', 'San Cassiano', 'La Villa'],
        '3-zinnen-dolomites' => ['Sesto', 'Sexten'],
        'grindelwald-wengen' => ['Kleine Scheidegg'],
        'serre-chevalier' => ['Briançon'],
        'les-arcs' => ['Bourg-Saint-Maurice'],
        'schladming-planai-hochwurzen' => ['Rohrmoos'],
    ];

    /** The best-known resorts, first to last: a head start among the "popular" ones until visitors' own lookups decide (Resort::scopePopular). */
    const WELL_KNOWN = [
        'chamonix-brevent-flegere', 'zermatt', 'kitzbuhel', 'val-thorens', 'verbier', 'cortina-dampezzo', 'st-anton', 'courchevel', 'val-disere',
        'davos-klosters-parsenn', 'alta-badia', 'ischgl', 'alpe-dhuez', 'livigno', 'st-moritz-corviglia', 'saalbach-hinterglemm', 'meribel',
        'val-gardena', 'grindelwald-wengen', 'solden', 'tignes', 'madonna-di-campiglio', 'laax', 'lech-zurs', 'avoriaz', 'breuil-cervinia',
        'engelberg-titlis', 'mayrhofen', 'la-plagne', 'kronplatz', 'saas-fee', 'schladming-planai-hochwurzen', 'les-arcs', 'sestriere', 'andermatt',
        'stubaier-gletscher', 'megeve', 'bormio', 'crans-montana', 'obergurgl-hochgurgl', 'morzine', 'courmayeur', 'arosa', 'kitzsteinhorn-kaprun',
        'flaine', 'alpe-di-siusi', 'lenzerheide', 'hintertuxer-gletscher', 'la-clusaz',
    ];

    /** Region pages (Resort::REGIONS): the hub, the countries and their parts. */
    const REGIONS = [
        'alps' => ['name' => 'The Alps', 'label' => 'Alpine', 'where' => 'the Alps', 'cc' => 'eu',
            'codes' => ['AT-7', 'AT-5', 'AT-6', 'AT-8', 'AT-2', 'AT-4', 'AT-3', 'CH-VS', 'CH-BE', 'CH-GR', 'CH-VD', 'CH-FR', 'CH-LU', 'CH-OW', 'CH-NW',
                'CH-UR', 'CH-SZ', 'CH-ZG', 'CH-GL', 'CH-SG', 'CH-AR', 'CH-AI', 'CH-ZH', 'CH-TI', 'FR-73', 'FR-74', 'FR-05', 'FR-38', 'FR-04', 'FR-06',
                'FR-26', 'FR-84', 'IT-BZ', 'IT-TN', 'IT-34', 'IT-36', 'IT-23', 'IT-21', 'IT-25', 'IT-42']],
        'austria' => ['name' => 'Austria', 'label' => 'Austrian', 'where' => 'Austria', 'codes' => ['AT-7', 'AT-5', 'AT-6', 'AT-8', 'AT-2', 'AT-4', 'AT-3']],
        'switzerland' => ['name' => 'Switzerland', 'label' => 'Swiss', 'where' => 'Switzerland', 'codes' => ['CH-VS', 'CH-BE', 'CH-GR', 'CH-VD', 'CH-FR',
            'CH-NE', 'CH-JU', 'CH-SO', 'CH-BL', 'CH-LU', 'CH-OW', 'CH-NW', 'CH-UR', 'CH-SZ', 'CH-ZG', 'CH-GL', 'CH-SG', 'CH-AR', 'CH-AI', 'CH-ZH', 'CH-TI']],
        'france' => ['name' => 'France', 'label' => 'French', 'where' => 'France', 'codes' => ['FR-73', 'FR-74', 'FR-05', 'FR-38', 'FR-04', 'FR-06', 'FR-26',
            'FR-84', 'FR-65', 'FR-09', 'FR-66', 'FR-31', 'FR-64', 'FR-11', 'FR-25', 'FR-39', 'FR-01', 'FR-88', 'FR-68', 'FR-67', 'FR-90', 'FR-70',
            'FR-63', 'FR-15', 'FR-48', 'FR-12', 'FR-43', 'FR-42', 'FR-07', 'FR-30', 'FR-2B']],
        'french-alps' => ['name' => 'French Alps', 'where' => 'the French Alps', 'parent' => 'france',
            'codes' => ['FR-73', 'FR-74', 'FR-05', 'FR-38', 'FR-04', 'FR-06', 'FR-26', 'FR-84']],
        'pyrenees' => ['name' => 'French Pyrenees', 'where' => 'the French Pyrenees', 'parent' => 'france', 'codes' => ['FR-65', 'FR-09', 'FR-66', 'FR-31', 'FR-64', 'FR-11']],
        'jura-and-vosges' => ['name' => 'Jura and Vosges', 'where' => 'the Jura and the Vosges', 'parent' => 'france',
            'codes' => ['FR-25', 'FR-39', 'FR-01', 'FR-88', 'FR-68', 'FR-67', 'FR-90', 'FR-70']],
        'massif-central' => ['name' => 'Massif Central', 'where' => 'the Massif Central', 'parent' => 'france',
            'codes' => ['FR-63', 'FR-15', 'FR-48', 'FR-12', 'FR-43', 'FR-42', 'FR-07', 'FR-30']],
        'corsica' => ['name' => 'Corsica', 'label' => 'Corsican', 'where' => 'Corsica', 'parent' => 'france', 'codes' => ['FR-2B']],
        'italy' => ['name' => 'Italy', 'label' => 'Italian', 'where' => 'Italy', 'codes' => ['IT-BZ', 'IT-TN', 'IT-34', 'IT-36', 'IT-23', 'IT-21', 'IT-25', 'IT-42',
            'IT-45', 'IT-52', 'IT-57', 'IT-62', 'IT-65', 'IT-67', 'IT-78', 'IT-82']],
        'dolomites' => ['name' => 'Dolomites and northeast Italy', 'where' => 'the Dolomites and northeast Italy', 'parent' => 'italy', 'codes' => ['IT-BZ', 'IT-TN', 'IT-34', 'IT-36']],
        'western-italian-alps' => ['name' => 'Western and central Italian Alps', 'where' => 'the western and central Italian Alps', 'parent' => 'italy',
            'codes' => ['IT-23', 'IT-21', 'IT-25', 'IT-42']],
        'apennines' => ['name' => 'Apennines and the south', 'label' => 'Apennine and southern Italian', 'where' => 'the Apennines and southern Italy', 'parent' => 'italy',
            'codes' => ['IT-45', 'IT-52', 'IT-57', 'IT-62', 'IT-65', 'IT-67', 'IT-78', 'IT-82']],
    ];

    /** Italian provinces, as the map data has them, to their region ("IT-BL" is Veneto). Bolzano and Trento stay. */
    const ITALIAN_PROVINCES = [
        'IT-34' => ['BL', 'VI', 'VR', 'TV', 'PD', 'RO', 'VE'], 'IT-36' => ['UD', 'PN', 'GO', 'TS'], 'IT-23' => ['AO'],
        'IT-21' => ['TO', 'CN', 'VB', 'VC', 'BI', 'NO', 'AL', 'AT'], 'IT-25' => ['BG', 'SO', 'BS', 'LC', 'CO', 'VA', 'PV', 'MI', 'MB', 'LO', 'CR', 'MN'],
        'IT-42' => ['IM', 'SV', 'GE', 'SP'], 'IT-45' => ['MO', 'RE', 'PR', 'BO', 'PC', 'FC', 'RA', 'RN', 'FE'],
        'IT-52' => ['PT', 'LU', 'MS', 'GR', 'SI', 'AR', 'FI', 'PO', 'PI', 'LI'], 'IT-55' => ['PG', 'TR'], 'IT-57' => ['MC', 'AP', 'FM', 'PU', 'AN'],
        'IT-62' => ['RI', 'FR', 'RM', 'LT', 'VT'], 'IT-65' => ['AQ', 'TE', 'CH', 'PE'], 'IT-67' => ['IS', 'CB'], 'IT-72' => ['AV', 'SA', 'BN', 'NA', 'CE'],
        'IT-77' => ['PZ', 'MT'], 'IT-78' => ['CS', 'CZ', 'KR', 'RC', 'VV'], 'IT-82' => ['CT', 'PA', 'ME', 'EN', 'SR', 'RG', 'CL', 'AG', 'TP'],
        'IT-88' => ['NU', 'SS', 'OR', 'CA', 'SU'],
    ];

    /** Our code for an ISO 3166-2 one in these countries: provinces to their region; anything else stays. */
    public static function code(string $iso): string
    {
        static $of = null;
        if ($of === null) {
            $of = [];
            foreach (self::ITALIAN_PROVINCES as $region => $provinces) {
                foreach ($provinces as $p) {
                    $of['IT-' . $p] = $region;
                }
            }
        }
        return $of[$iso] ?? $iso;
    }

    public static function has(?string $code): bool
    {
        return isset(self::ALL[$code ?? '']);
    }
}

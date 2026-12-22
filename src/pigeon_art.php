<?php
declare(strict_types=1);

require_once __DIR__ . '/pigeon.php';

/**
 * Illustrazioni e markup del piccione.
 *
 * L'unico piccione usato dall'interfaccia è Pip, quello delle animazioni
 * Lottie in `assets/lottie/`. `assets/pip.svg` è il simbolo statico di Pip e
 * serve come fallback senza JavaScript; `pip-style.js` colora e veste le
 * animazioni a runtime. Personalità e fame restano classi CSS
 * `pigeon--<personalità>` e `pigeon--<fame>`.
 */

function pigeon_state_classes(?string $personality = null, ?int $hunger = null): string
{
    $classes = [];

    if ($personality !== null && in_array($personality, pigeon_personalities(), true)) {
        $classes[] = 'pigeon--' . $personality;
    }
    if ($hunger !== null) {
        $classes[] = 'pigeon--' . hunger_band($hunger);
    }

    return implode(' ', $classes);
}

/**
 * Animazioni Lottie disponibili nel pacchetto Pip.
 *
 * @return list<string>
 */
function pigeon_lottie_animations(): array
{
    return [
        'idle', 'walk', 'peck', 'coo', 'fly', 'turn', 'hop', 'sleep',
        'happy', 'dance', 'read', 'sad', 'skate', 'eat', 'flies-around',
    ];
}

function pigeon_lottie_version(): string
{
    static $version = null;
    if ($version !== null) {
        return $version;
    }

    $latest = 0;
    $pattern = dirname(__DIR__) . '/assets/lottie/pip-*.json';
    foreach (glob($pattern) ?: [] as $file) {
        $mtime = @filemtime($file);
        if ($mtime !== false && $mtime > $latest) {
            $latest = $mtime;
        }
    }

    $version = $latest > 0 ? (string) $latest : '';
    return $version;
}

/**
 * Piccione animato (Pip) con Lottie. Il contenitore parte con il simbolo
 * statico `assets/pip.svg` come fallback e viene sostituito dall'animazione
 * SVG locale quando `lottie-web` è disponibile. `pip-style.js` applica a
 * runtime piumaggio, occhi, accessori e cibo scelti per il piccione.
 *
 * @param array<string, mixed> $style
 */
function pigeon_lottie_html(string $animation = 'idle', string $extraClasses = '', array $style = []): string
{
    if (!in_array($animation, pigeon_lottie_animations(), true)) {
        $animation = 'idle';
    }
    $look = pigeon_normalize_style($style);

    $classes = trim('pigeon-art pigeon-photo pigeon-lottie ' . $extraClasses);
    $attributes = sprintf(
        'data-pigeon-color="%s" data-pigeon-food="%s"',
        e($look['color']),
        e($look['food'])
    );
    if ($look['eyes'] !== null) {
        $attributes .= ' data-pigeon-eyes="' . e($look['eyes']) . '"';
    }
    if ($look['accessories'] !== []) {
        $attributes .= ' data-pigeon-accessories="' . e(implode(',', $look['accessories'])) . '"';
    }

    return sprintf(
        '<span class="%s" data-pigeon-lottie data-lottie-animation="%s"'
        . ' data-lottie-base="%s" data-lottie-version="%s" data-lottie-src="%s" %s aria-hidden="true">'
        . '<img class="pigeon-photo-img pigeon-lottie-fallback" src="%s" alt=""'
        . ' width="512" height="512" draggable="false" decoding="async">'
        . '<span class="pigeon-lottie-canvas" data-lottie-canvas></span></span>',
        e($classes),
        e($animation),
        e(url('assets/lottie/')),
        e(pigeon_lottie_version()),
        e(asset_url('assets/lottie/pip-' . $animation . '.json')),
        $attributes,
        e(asset_url('assets/pip.svg'))
    );
}

/**
 * Alias storico per il piccione animato: restituisce sempre Pip in idle.
 * In questo modo topbar, home, auth e profilo non usano più la fotografia
 * ma lo stesso piccione delle animazioni.
 */
function pigeon_art_svg(string $extraClasses = ''): string
{
    return pigeon_lottie_html('idle', $extraClasses);
}

/**
 * Simbolo statico di Pip: usato per gli avatar dei messaggi del piccione e
 * come fallback quando Lottie non è attivo.
 */
function pigeon_static_svg(string $extraClasses = ''): string
{
    $classes = trim('pigeon-art pigeon-photo ' . $extraClasses);

    return sprintf(
        '<span class="%s" aria-hidden="true">'
        . '<img class="pigeon-photo-img" src="%s" alt="" width="512" height="512"'
        . ' draggable="false" decoding="async"></span>',
        e($classes),
        e(asset_url('assets/pip.svg'))
    );
}

/**
 * Piccionaia stilizzata: una sola apertura, come una vera casetta per piccioni.
 * Viene usata come "casa" del piccione nella chat; il piccione però vola
 * libero sopra i messaggi invece di restare dentro la casetta.
 */
function pigeon_dovecote_svg(string $extraClasses = ''): string
{
    $classes = trim('pigeon-dovecote-art ' . $extraClasses);
    $svg = <<<'SVG'
<svg class="%s" viewBox="0 0 120 120" aria-hidden="true" focusable="false">
  <ellipse class="dovecote-shadow" cx="60" cy="112" rx="27" ry="4"/>
  <rect class="dovecote-post" x="55" y="96" width="10" height="17" rx="4"/>
  <path class="dovecote-roof" d="M8 54 L60 15 L112 54 Z"/>
  <path class="dovecote-roof-shade" d="M60 15 L112 54 L60 54 Z"/>
  <rect class="dovecote-house" x="20" y="51" width="80" height="49" rx="7"/>
  <rect class="dovecote-trim" x="17" y="49" width="86" height="6" rx="3"/>
  <path class="dovecote-plank" d="M32 58 V95"/>
  <path class="dovecote-plank" d="M60 58 V95"/>
  <path class="dovecote-plank" d="M88 58 V95"/>
  <circle class="dovecote-slot" cx="60" cy="72" r="15"/>
  <circle class="dovecote-slot-rim" cx="60" cy="72" r="18"/>
  <rect class="dovecote-perch" x="44" y="90" width="32" height="4" rx="2"/>
</svg>
SVG;

    return sprintf($svg, e($classes));
}

function pigeon_egg_svg(string $extraClasses = ''): string
{
    $classes = trim('pigeon-art pigeon-art--egg ' . $extraClasses);
    $svg = <<<'SVG'
<svg class="%s" viewBox="0 0 120 120" aria-hidden="true" focusable="false">
  <ellipse class="pigeon-shadow" cx="60" cy="105" rx="24" ry="5"/>
  <path class="pigeon-egg-shape" d="M60 20 C42 20 30 48 30 70 C30 90 43 102 60 102 C77 102 90 90 90 70 C90 48 78 20 60 20 Z"/>
  <path class="pigeon-egg-shine" d="M45 42 C48 34 52 29 57 26"/>
  <circle class="pigeon-egg-speck" cx="51" cy="61" r="2.1"/>
  <circle class="pigeon-egg-speck" cx="69" cy="55" r="1.5"/>
  <circle class="pigeon-egg-speck" cx="63" cy="78" r="2.4"/>
  <circle class="pigeon-egg-speck" cx="47" cy="83" r="1.4"/>
</svg>
SVG;

    return sprintf($svg, e($classes));
}

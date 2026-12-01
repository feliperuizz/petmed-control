<?php
/** Gera os ícones do PWA (pata de cachorro + cápsula) com GD. Uso: php bin/make_icons.php */
declare(strict_types=1);

$out = dirname(__DIR__) . '/public/assets/icons';
@mkdir($out, 0775, true);

function paw(GdImage $im, float $cx, float $cy, float $s, int $color): void
{
    imagefilledellipse($im, (int) $cx, (int) ($cy + 0.18 * $s), (int) (0.62 * $s), (int) (0.52 * $s), $color);
    foreach ([[-0.36, -0.12], [-0.13, -0.36], [0.13, -0.36], [0.36, -0.12]] as [$dx, $dy]) {
        imagefilledellipse($im, (int) ($cx + $dx * $s), (int) ($cy + $dy * $s), (int) (0.22 * $s), (int) (0.29 * $s), $color);
    }
}

function icon(int $size, bool $maskable, bool $badge = false): GdImage
{
    $sc = 4; // supersampling para bordas suaves
    $S = $size * $sc;
    $im = imagecreatetruecolor($S, $S);
    imagesavealpha($im, true);
    imagealphablending($im, true);
    $transparent = imagecolorallocatealpha($im, 0, 0, 0, 127);
    imagefill($im, 0, 0, $transparent);

    if ($badge) {
        paw($im, $S / 2, $S / 2 + $S * 0.04, $S * 0.9, imagecolorallocate($im, 255, 255, 255));
    } else {
        // fundo em degradê verde-água
        $r = $maskable ? 0 : (int) ($S * 0.22);
        for ($y = 0; $y < $S; $y++) {
            $t = $y / $S;
            $c = imagecolorallocate($im, (int) (15 + (20 - 15) * $t), (int) (118 + (184 - 118) * $t), (int) (110 + (166 - 110) * $t));
            imageline($im, 0, $y, $S, $y, $c);
        }
        if ($r > 0) { // cantos arredondados
            $mask = imagecolorallocatealpha($im, 0, 0, 0, 127);
            imagealphablending($im, false);
            for ($y = 0; $y < $S; $y++) {
                for ($x = 0; $x < $S; $x++) {
                    $dx = max($r - $x, 0, $x - ($S - 1 - $r));
                    $dy = max($r - $y, 0, $y - ($S - 1 - $r));
                    if ($dx * $dx + $dy * $dy > $r * $r) {
                        imagesetpixel($im, $x, $y, $mask);
                    }
                }
            }
            imagealphablending($im, true);
        }
        $scale = $maskable ? 0.62 : 0.78;
        paw($im, $S * 0.47, $S * 0.5, $S * $scale * 0.85, imagecolorallocate($im, 255, 255, 255));
        // cápsula no canto
        $cx = $S * 0.74; $cy = $S * 0.74; $w = $S * $scale * 0.34; $h = $w * 0.46;
        $white = imagecolorallocate($im, 255, 255, 255);
        $amber = imagecolorallocate($im, 251, 191, 36);
        $rose = imagecolorallocate($im, 244, 63, 94);
        imagesetthickness($im, (int) ($S * 0.012));
        imagefilledellipse($im, (int) $cx, (int) $cy, (int) ($w + $S * 0.035), (int) ($h + $S * 0.035), $white);
        imagefilledellipse($im, (int) ($cx - $w / 4), (int) $cy, (int) ($w / 2 + 2), (int) $h, $amber);
        imagefilledellipse($im, (int) ($cx + $w / 4), (int) $cy, (int) ($w / 2 + 2), (int) $h, $rose);
        imagefilledrectangle($im, (int) ($cx - $w / 4), (int) ($cy - $h / 2), (int) $cx, (int) ($cy + $h / 2), $amber);
        imagefilledrectangle($im, (int) $cx, (int) ($cy - $h / 2), (int) ($cx + $w / 4), (int) ($cy + $h / 2), $rose);
    }

    $dst = imagecreatetruecolor($size, $size);
    imagesavealpha($dst, true);
    imagealphablending($dst, false);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
    imagecopyresampled($dst, $im, 0, 0, 0, 0, $size, $size, $S, $S);
    imagedestroy($im);
    return $dst;
}

foreach ([['icon-192.png', 192, false], ['icon-512.png', 512, false], ['maskable-512.png', 512, true], ['apple-touch-icon.png', 180, true]] as [$name, $size, $mask]) {
    imagepng(icon($size, $mask), "$out/$name");
    echo "ok $name\n";
}
imagepng(icon(96, false, true), "$out/badge-96.png");
echo "ok badge-96.png\n";

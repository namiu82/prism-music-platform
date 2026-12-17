<?php
declare(strict_types=1);

/**
 * Generates 3 pleasant 15-second instrumental synth WAV audio jingles
 * stored at assets/ads/ad_01.wav, ad_02.wav, ad_03.wav for Free-tier ads.
 *
 * Usage: php database/generate_ads.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$adsDir = dirname(__DIR__) . '/assets/ads';
if (!is_dir($adsDir)) {
    mkdir($adsDir, 0777, true);
}

$sampleRate = 22050;
$durationSec = 15.0;
$totalSamples = (int)($sampleRate * $durationSec);

function write_wav_pcm16(string $path, int $sampleRate, array $samples): void
{
    $numSamples = count($samples);
    $dataSize = $numSamples * 2;
    $riffSize = 36 + $dataSize;

    $header = pack(
        'A4VA4A4VvvVVvvA4V',
        'RIFF',
        $riffSize,
        'WAVE',
        'fmt ',
        16,             // PCM fmt chunk size
        1,              // PCM format
        1,              // mono
        $sampleRate,
        $sampleRate * 2, // byte rate
        2,              // block align
        16,             // bits per sample
        'data',
        $dataSize
    );

    $pcm = '';
    // Pack in chunks for speed and low memory
    $chunkSize = 4096;
    for ($offset = 0; $offset < $numSamples; $offset += $chunkSize) {
        $slice = array_slice($samples, $offset, $chunkSize);
        $pcm .= pack('v*', ...$slice);
    }

    file_put_contents($path, $header . $pcm);
}

function synth_ad_track(int $sampleRate, int $totalSamples, array $chords, array $arpNotes, float $bpm, float $warmth): array
{
    $out = [];
    $chordDur = ($totalSamples / $sampleRate) / count($chords);
    $stepDur = 60.0 / $bpm / 2.0; // eighth-note chime arpeggio
    $twoPi = 2.0 * M_PI;
    $totalSec = $totalSamples / $sampleRate;

    for ($i = 0; $i < $totalSamples; $i++) {
        $t = $i / $sampleRate;

        // Smooth master fade-in (0.4s) & fade-out (0.8s)
        $masterEnv = 1.0;
        if ($t < 0.4) {
            $masterEnv = $t / 0.4;
        } elseif ($t > $totalSec - 0.8) {
            $masterEnv = max(0.0, ($totalSec - $t) / 0.8);
        }

        // Chord pad with soft attack/release envelope per bar
        $cIdx = min(count($chords) - 1, (int)floor($t / $chordDur));
        $cLocal = $t - ($cIdx * $chordDur);
        $cEnv = min(1.0, $cLocal / 0.12) * min(1.0, max(0.0, ($chordDur - $cLocal) / 0.15));
        $chord = $chords[$cIdx];

        $pad = 0.0;
        foreach ($chord as $freq) {
            $pad += sin($twoPi * $freq * $t) * 0.72
                  + sin($twoPi * ($freq * 2.0) * $t) * $warmth;
        }
        $pad = ($pad / count($chord)) * 0.34 * (0.35 + 0.65 * $cEnv);

        // Gentle bell/Rhodes melody arpeggio
        $stepIdx = (int)floor($t / $stepDur);
        $stepLocal = $t - ($stepIdx * $stepDur);
        $arpFreq = $arpNotes[$stepIdx % count($arpNotes)];
        $arpEnv = exp(-$stepLocal * 6.5) * min(1.0, $stepLocal / 0.012);
        $arp = (sin($twoPi * $arpFreq * $t) + 0.25 * sin($twoPi * $arpFreq * 2.0 * $t)) * 0.26 * $arpEnv;

        // Soft sub-bass pulse on root
        $bassFreq = $chord[0] / 2.0;
        $beatLocal = fmod($t, 60.0 / $bpm);
        $bassEnv = exp(-$beatLocal * 3.8);
        $bass = sin($twoPi * $bassFreq * $t) * 0.20 * $bassEnv;

        $mix = ($pad + $arp + $bass) * $masterEnv;
        $clamped = max(-0.92, min(0.92, $mix));
        $intVal = (int)round($clamped * 32767);
        $out[] = $intVal < 0 ? $intVal + 65536 : $intVal;
    }

    return $out;
}

$presets = [
    'ad_01.wav' => [
        // PRISM Cao Cấp — Modern warm Cmaj7 -> Am7 -> Fmaj7 -> G6
        'chords' => [
            [261.63, 329.63, 392.00, 493.88],
            [220.00, 261.63, 329.63, 392.00],
            [174.61, 220.00, 261.63, 329.63],
            [196.00, 246.94, 293.66, 329.63],
        ],
        'arp' => [523.25, 659.25, 783.99, 987.77, 783.99, 659.25, 587.33, 659.25],
        'bpm' => 104.0,
        'warmth' => 0.18,
    ],
    'ad_02.wav' => [
        // Ưu đãi Sinh Viên — Bright upbeat Dmaj9 -> Bm7 -> Gmaj7 -> A7sus4
        'chords' => [
            [293.66, 369.99, 440.00, 554.37],
            [246.94, 293.66, 369.99, 440.00],
            [196.00, 246.94, 293.66, 369.99],
            [220.00, 293.66, 329.63, 392.00],
        ],
        'arp' => [587.33, 739.99, 880.00, 1108.73, 880.00, 739.99, 659.25, 739.99],
        'bpm' => 116.0,
        'warmth' => 0.22,
    ],
    'ad_03.wav' => [
        // PRISM Gia Đình — Cozy warm Fmaj7 -> Dm7 -> Bbmaj7 -> C9
        'chords' => [
            [174.61, 220.00, 261.63, 329.63],
            [146.83, 220.00, 261.63, 349.23],
            [233.08, 293.66, 349.23, 440.00],
            [261.63, 329.63, 392.00, 466.16],
        ],
        'arp' => [349.23, 440.00, 523.25, 659.25, 587.33, 523.25, 440.00, 523.25],
        'bpm' => 96.0,
        'warmth' => 0.14,
    ],
];

foreach ($presets as $file => $cfg) {
    $samples = synth_ad_track($sampleRate, $totalSamples, $cfg['chords'], $cfg['arp'], $cfg['bpm'], $cfg['warmth']);
    $dest = $adsDir . '/' . $file;
    write_wav_pcm16($dest, $sampleRate, $samples);
    echo sprintf("Generated %s (%d bytes, %.1fs)\n", $file, filesize($dest), $durationSec);
}

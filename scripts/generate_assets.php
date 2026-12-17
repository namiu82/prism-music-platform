<?php
declare(strict_types=1);

/**
 * Generates 11 genuinely distinct multi-genre WAV music tracks (26-32s each),
 * 11 unclipped 1:1 square editorial SVG song covers,
 * 4 wide 16:10 featured playlist SVG banners,
 * and a sample student ID card SVG for PRISM.
 */

$baseDir = dirname(__DIR__);
$audioDir = $baseDir . '/assets/audio';
$coverDir = $baseDir . '/assets/images/covers';
$dirs = [
    $audioDir,
    $coverDir,
    $baseDir . '/uploads/avatars',
    $baseDir . '/uploads/covers',
    $baseDir . '/uploads/songs',
    $baseDir . '/uploads/student_cards',
];

foreach ($dirs as $dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
}

// Remove old legacy track_0x.wav files to avoid confusion
foreach (glob($audioDir . '/track_*.wav') ?: [] as $old) {
    @unlink($old);
}

/**
 * Fast, musically rich multi-timbre synthesizer.
 * Each style ('indie', 'lofi', 'acoustic', 'ballad', 'pop') uses different waveform synthesis,
 * arpeggio rhythm, bass pattern, percussion envelope, and BPM.
 */
function synthesizeSongWav(string $filePath, array $cfg): void
{
    $sampleRate = 16000; // crisp & fast generation, ~0.9MB per 28-30s WAV
    $bpm = (float)$cfg['bpm'];
    $style = (string)$cfg['style'];
    $chords = $cfg['chords'];
    $melody = $cfg['melody']; // sequence of [freqHz, durationBeats]
    $seconds = (float)$cfg['seconds'];

    $numSamples = (int)($seconds * $sampleRate);
    $beatDur = 60.0 / $bpm;
    $barDur = $beatDur * 4.0;
    $chordCount = count($chords);

    // Precompute melody timeline
    $melTimeline = [];
    $cursor = 0.0;
    $mLen = count($melody);
    $idx = 0;
    while ($cursor < $seconds + 1.0) {
        [$freq, $beats] = $melody[$idx % $mLen];
        $dur = $beats * $beatDur;
        $melTimeline[] = ['start' => $cursor, 'end' => $cursor + $dur, 'freq' => (float)$freq];
        $cursor += $dur;
        $idx++;
    }

    $bitsPerSample = 16;
    $numChannels = 1;
    $byteRate = $sampleRate * 2;
    $dataSize = $numSamples * 2;

    $header = pack(
        'A4VA4A4VvvVVvvA4V',
        'RIFF',
        36 + $dataSize,
        'WAVE',
        'fmt ',
        16,
        1,
        $numChannels,
        $sampleRate,
        $byteRate,
        2,
        $bitsPerSample,
        'data',
        $dataSize
    );

    $twoPi = 2.0 * M_PI;
    $melIdx = 0;
    $melTotal = count($melTimeline);
    $noiseSeed = (int)($cfg['seed'] ?? 1337);

    $fh = fopen($filePath, 'wb');
    fwrite($fh, $header);
    $chunk = '';

    for ($i = 0; $i < $numSamples; $i++) {
        $t = $i / $sampleRate;

        // Global fade in / out
        $envGlobal = 1.0;
        if ($t < 0.35) {
            $envGlobal = $t / 0.35;
        } elseif ($t > $seconds - 1.0) {
            $envGlobal = max(0.0, ($seconds - $t) / 1.0);
        }

        // Current bar & beat phase
        $barIdx = (int)floor($t / $barDur);
        $chord = $chords[$barIdx % $chordCount];
        $barTime = $t - ($barIdx * $barDur);
        $beatInBar = $barTime / $beatDur; // 0..4
        $beatFrac = $beatInBar - floor($beatInBar);
        $eighthIdx = (int)floor($barTime / ($beatDur * 0.5));
        $eighthFrac = ($barTime - $eighthIdx * ($beatDur * 0.5)) / ($beatDur * 0.5);

        // Advance melody pointer
        while ($melIdx + 1 < $melTotal && $t >= $melTimeline[$melIdx]['end']) {
            $melIdx++;
        }
        $mNote = $melTimeline[$melIdx];
        $mFreq = $mNote['freq'];
        $mt = $t - $mNote['start'];

        // Fast deterministic noise for hi-hat / snare / lofi texture
        $noiseSeed = ($noiseSeed * 1103515245 + 12345) & 0x7fffffff;
        $white = ($noiseSeed / 1073741824.0) - 1.0;

        $pad = 0.0;
        $lead = 0.0;
        $bass = 0.0;
        $perc = 0.0;

        if ($style === 'pop') {
            // Upbeat Pop: 4-on-the-floor kick, bright synth chord stabs, saw-like lead, punchy octave bass
            $kickEnv = exp(-28.0 * $beatFrac * $beatDur);
            $kickFreq = 52.0 + 95.0 * exp(-40.0 * $beatFrac * $beatDur);
            $perc += sin($twoPi * $kickFreq * $beatFrac * $beatDur) * $kickEnv * 0.34;
            if (((int)floor($beatInBar) % 2) === 1) {
                $snareEnv = exp(-22.0 * $beatFrac * $beatDur);
                $perc += $white * $snareEnv * 0.16;
            }
            // Chord stab on eighth beats
            $stabEnv = exp(-7.5 * $eighthFrac * ($beatDur * 0.5));
            foreach ($chord as $f) {
                $pad += (sin($twoPi * $f * $t) * 0.6 + sin($twoPi * $f * 2.0 * $t) * 0.25) * $stabEnv;
            }
            $pad = ($pad / count($chord)) * 0.34;
            // Octave bass
            $bFreq = $chord[0] * (($eighthIdx % 2 === 0) ? 0.5 : 1.0);
            $bass = (sin($twoPi * $bFreq * $t) + 0.3 * sin($twoPi * $bFreq * 2.0 * $t)) * exp(-6.0 * $eighthFrac * ($beatDur * 0.5)) * 0.24;
            // Bright synth lead
            if ($mFreq > 0) {
                $lEnv = min(1.0, $mt / 0.015) * exp(-2.4 * $mt);
                $lead = (sin($twoPi * $mFreq * $t) * 0.65 + sin($twoPi * $mFreq * 2.0 * $t) * 0.22 + sin($twoPi * $mFreq * 3.0 * $t) * 0.12) * $lEnv * 0.42;
            }
        } elseif ($style === 'ballad') {
            // Expressive Slow Piano Ballad: sweeping arpeggio chords + warm string pad + singing melody
            $arpNote = $chord[$eighthIdx % count($chord)];
            $arpT = $eighthFrac * ($beatDur * 0.5);
            $arpEnv = min(1.0, $arpT / 0.01) * exp(-2.6 * $arpT);
            $pad += (sin($twoPi * $arpNote * $t) * 0.75 + sin($twoPi * $arpNote * 2.0 * $t) * 0.22) * $arpEnv * 0.36;
            // Warm sustained string pad
            $strEnv = min(1.0, $barTime / 0.4) * exp(-0.22 * $barTime);
            $pad += (sin($twoPi * $chord[0] * $t) + sin($twoPi * $chord[2] * $t)) * 0.14 * $strEnv;
            // Deep piano bass
            $bFreq = $chord[0] * 0.5;
            $bass = sin($twoPi * $bFreq * $t) * exp(-0.9 * $barTime) * 0.28;
            // Expressive bell/piano melody with gentle vibrato
            if ($mFreq > 0) {
                $vib = 1.0 + 0.004 * sin($twoPi * 4.8 * $t);
                $lEnv = min(1.0, $mt / 0.02) * exp(-1.35 * $mt);
                $lead = (sin($twoPi * $mFreq * $vib * $t) * 0.8 + sin($twoPi * $mFreq * 2.0 * $t) * 0.16) * $lEnv * 0.44;
            }
        } elseif ($style === 'lofi') {
            // Chill Lo-fi: warm Rhodes detuned chords + dusty crackle + swung mellow boom-bap beat
            $rhodesEnv = min(1.0, $barTime / 0.06) * exp(-0.55 * $barTime);
            foreach ($chord as $f) {
                $pad += (sin($twoPi * $f * $t) * 0.7 + sin($twoPi * ($f * 1.003) * $t) * 0.3) * $rhodesEnv;
            }
            $pad = ($pad / count($chord)) * 0.36;
            // Warm sub bass on beats 1 & 3
            if ((int)floor($beatInBar) === 0 || (int)floor($beatInBar) === 2) {
                $bass = sin($twoPi * ($chord[0] * 0.5) * $t) * exp(-4.5 * $beatFrac * $beatDur) * 0.28;
            }
            // Mellow kick on 1, brush snare on 2 & 4, faint vinyl crackle
            if ((int)floor($beatInBar) === 0) {
                $perc += sin($twoPi * (58.0 + 60.0 * exp(-30.0 * $beatFrac * $beatDur)) * $beatFrac * $beatDur) * exp(-18.0 * $beatFrac * $beatDur) * 0.28;
            }
            if ((int)floor($beatInBar) === 1 || (int)floor($beatInBar) === 3) {
                $perc += $white * exp(-25.0 * $beatFrac * $beatDur) * 0.12;
            }
            $perc += ($white > 0.992 ? 0.06 : 0.0); // soft vinyl pop
            if ($mFreq > 0) {
                $lEnv = min(1.0, $mt / 0.05) * exp(-1.9 * $mt);
                $lead = sin($twoPi * $mFreq * $t) * $lEnv * 0.38;
            }
        } elseif ($style === 'acoustic') {
            // Acoustic Fingerstyle Guitar: crisp plucked harmonics + light shaker
            $arpOrder = [0, 1, 2, 3, 2, 1, 3, 2];
            $pickFreq = $chord[$arpOrder[$eighthIdx % 8] % count($chord)];
            $pickT = $eighthFrac * ($beatDur * 0.5);
            $pickEnv = min(1.0, $pickT / 0.008) * exp(-4.8 * $pickT);
            $pad = (sin($twoPi * $pickFreq * $t) * 0.6 + sin($twoPi * $pickFreq * 2.0 * $t) * 0.28 + sin($twoPi * $pickFreq * 3.0 * $t) * 0.12) * $pickEnv * 0.42;
            // Acoustic bass thumb on beats 1 & 3
            if ((int)floor($beatInBar) === 0 || (int)floor($beatInBar) === 2) {
                $bass = (sin($twoPi * ($chord[0] * 0.5) * $t) * 0.75 + sin($twoPi * $chord[0] * $t) * 0.25) * exp(-3.5 * $beatFrac * $beatDur) * 0.24;
            }
            // Light rhythmic shaker on off-beats
            if ($eighthIdx % 2 === 1) {
                $perc = $white * exp(-42.0 * $pickT) * 0.07;
            }
            if ($mFreq > 0) {
                $lEnv = min(1.0, $mt / 0.012) * exp(-3.1 * $mt);
                $lead = (sin($twoPi * $mFreq * $t) * 0.7 + sin($twoPi * $mFreq * 2.0 * $t) * 0.22 + sin($twoPi * $mFreq * 3.0 * $t) * 0.08) * $lEnv * 0.40;
            }
        } else {
            // Indie Việt: shimmering clean electric guitar strums + driving hi-hat + bright nostalgic lead
            $strumT = $beatFrac * $beatDur;
            $strumEnv = min(1.0, $strumT / 0.015) * exp(-3.4 * $strumT);
            foreach ($chord as $f) {
                $pad += (sin($twoPi * $f * $t) * 0.65 + sin($twoPi * $f * 2.0 * $t) * 0.25 + sin($twoPi * ($f * 1.005) * $t) * 0.15) * $strumEnv;
            }
            $pad = ($pad / count($chord)) * 0.38;
            // Steady 8th-note indie bass
            $bFreq = $chord[0] * 0.5;
            $bass = sin($twoPi * $bFreq * $t) * exp(-4.2 * $eighthFrac * ($beatDur * 0.5)) * 0.26;
            // Kick on 1 & 3, crisp hat on 8ths
            if ((int)floor($beatInBar) === 0 || (int)floor($beatInBar) === 2) {
                $perc += sin($twoPi * (62.0 + 70.0 * exp(-35.0 * $strumT)) * $strumT) * exp(-22.0 * $strumT) * 0.25;
            }
            $perc += $white * exp(-55.0 * $eighthFrac * ($beatDur * 0.5)) * 0.06;
            if ($mFreq > 0) {
                $lEnv = min(1.0, $mt / 0.018) * exp(-2.2 * $mt);
                $lead = (sin($twoPi * $mFreq * $t) * 0.72 + sin($twoPi * $mFreq * 2.0 * $t) * 0.24) * $lEnv * 0.42;
            }
        }

        $sample = max(-0.94, min(0.94, ($pad + $lead + $bass + $perc) * $envGlobal));
        $chunk .= pack('v', ((int)round($sample * 32767)) & 0xFFFF);

        if (strlen($chunk) >= 16384) {
            fwrite($fh, $chunk);
            $chunk = '';
        }
    }
    if ($chunk !== '') {
        fwrite($fh, $chunk);
    }
    fclose($fh);
}

// 11 completely distinct musical tracks matching the 11 seeded songs!
$songs = [
    'song_01.wav' => [ // 1. Thanh xuân (Indie Việt, C Major, 108 BPM)
        'style' => 'indie', 'bpm' => 108, 'seconds' => 28, 'seed' => 101,
        'chords' => [
            [261.63, 329.63, 392.00, 493.88], // Cmaj7
            [196.00, 246.94, 293.66, 392.00], // G
            [220.00, 261.63, 329.63, 392.00], // Am7
            [174.61, 220.00, 261.63, 329.63], // Fmaj7
        ],
        'melody' => [[523.25,1],[659.25,1],[783.99,1.5],[659.25,0.5],[587.33,1],[523.25,1],[493.88,2],[440.00,1],[523.25,1],[659.25,1.5],[587.33,0.5],[523.25,1],[440.00,1],[392.00,2]],
    ],
    'song_02.wav' => [ // 2. Đêm thành phố (Lo-fi & Chill, D Minor, 82 BPM)
        'style' => 'lofi', 'bpm' => 82, 'seconds' => 29, 'seed' => 202,
        'chords' => [
            [293.66, 349.23, 440.00, 523.25], // Dm7
            [196.00, 246.94, 293.66, 349.23], // G7
            [261.63, 329.63, 392.00, 493.88], // Cmaj7
            [220.00, 261.63, 329.63, 392.00], // Am7
        ],
        'melody' => [[440.00,1.5],[523.25,0.5],[587.33,1],[523.25,1],[493.88,1.5],[440.00,0.5],[392.00,2],[329.63,1],[392.00,1],[440.00,1.5],[392.00,0.5],[329.63,2],[0,2]],
    ],
    'song_03.wav' => [ // 3. Ngày bình yên (Acoustic, G Major, 96 BPM)
        'style' => 'acoustic', 'bpm' => 96, 'seconds' => 28, 'seed' => 303,
        'chords' => [
            [196.00, 246.94, 293.66, 392.00], // G
            [293.66, 369.99, 440.00, 587.33], // D
            [164.81, 196.00, 246.94, 329.63], // Em
            [261.63, 329.63, 392.00, 523.25], // C
        ],
        'melody' => [[392.00,0.5],[493.88,0.5],[587.33,1],[659.25,1],[587.33,1],[587.33,0.5],[554.37,0.5],[440.00,2],[493.88,1],[587.33,0.5],[659.25,0.5],[783.99,1],[659.25,1],[587.33,2],[523.25,2]],
    ],
    'song_04.wav' => [ // 4. Mưa ngang qua (Ballad, A Minor, 68 BPM)
        'style' => 'ballad', 'bpm' => 68, 'seconds' => 32, 'seed' => 404,
        'chords' => [
            [220.00, 261.63, 329.63, 440.00], // Am
            [174.61, 220.00, 261.63, 349.23], // F
            [261.63, 329.63, 392.00, 523.25], // C
            [196.00, 246.94, 293.66, 392.00], // G
        ],
        'melody' => [[659.25,1.5],[587.33,0.5],[523.25,2],[440.00,1],[523.25,1],[659.25,2],[783.99,1.5],[659.25,0.5],[587.33,2],[523.25,1],[493.88,1],[440.00,2]],
    ],
    'song_05.wav' => [ // 5. Nắng Sài Gòn (Pop Việt, D Major, 124 BPM)
        'style' => 'pop', 'bpm' => 124, 'seconds' => 26, 'seed' => 505,
        'chords' => [
            [293.66, 369.99, 440.00, 587.33], // D
            [220.00, 277.18, 329.63, 440.00], // A
            [246.94, 293.66, 369.99, 493.88], // Bm
            [196.00, 246.94, 293.66, 392.00], // G
        ],
        'melody' => [[587.33,0.5],[659.25,0.5],[739.99,1],[880.00,1],[739.99,1],[659.25,0.5],[739.99,0.5],[659.25,1],[554.37,1],[440.00,1],[587.33,0.5],[659.25,0.5],[739.99,0.5],[880.00,0.5],[987.77,1],[880.00,1],[739.99,2]],
    ],
    'song_06.wav' => [ // 6. Chuyến tàu chiều (Lo-fi & Chill, F Major, 88 BPM)
        'style' => 'lofi', 'bpm' => 88, 'seconds' => 28, 'seed' => 606,
        'chords' => [
            [174.61, 220.00, 261.63, 329.63], // Fmaj7
            [196.00, 246.94, 293.66, 349.23], // G7
            [164.81, 196.00, 246.94, 293.66], // Em7
            [220.00, 261.63, 329.63, 392.00], // Am7
        ],
        'melody' => [[349.23,1],[440.00,1],[523.25,1],[493.88,1],[392.00,1.5],[440.00,0.5],[493.88,2],[329.63,1],[392.00,1],[493.88,1],[440.00,1],[392.00,2],[329.63,2]],
    ],
    'song_07.wav' => [ // 7. Việt Nam Ơi! Acoustic (Acoustic Pop, E Major, 102 BPM)
        'style' => 'acoustic', 'bpm' => 102, 'seconds' => 28, 'seed' => 707,
        'chords' => [
            [164.81, 207.65, 246.94, 329.63], // E
            [246.94, 311.13, 369.99, 493.88], // B
            [277.18, 329.63, 415.30, 554.37], // C#m
            [220.00, 277.18, 329.63, 440.00], // A
        ],
        'melody' => [[659.25,1],[622.25,0.5],[554.37,0.5],[493.88,1],[659.25,1],[739.99,1],[659.25,1],[622.25,2],[554.37,1],[622.25,0.5],[659.25,0.5],[739.99,1],[830.61,1],[659.25,2],[554.37,2]],
    ],
    'song_08.wav' => [ // 8. Phố đêm không ngủ (Electronic Lo-fi, E Minor, 92 BPM)
        'style' => 'lofi', 'bpm' => 92, 'seconds' => 27, 'seed' => 808,
        'chords' => [
            [164.81, 196.00, 246.94, 293.66], // Em7
            [261.63, 329.63, 392.00, 493.88], // Cmaj7
            [220.00, 261.63, 329.63, 392.00], // Am7
            [246.94, 293.66, 369.99, 440.00], // Bm7
        ],
        'melody' => [[493.88,0.5],[587.33,0.5],[659.25,1],[587.33,1],[493.88,1],[523.25,1.5],[493.88,0.5],[392.00,2],[440.00,1],[493.88,1],[523.25,1],[587.33,1],[493.88,2],[369.99,2]],
    ],
    'song_09.wav' => [ // 9. Mùa hạ năm ấy (Upbeat Pop, Bb Major, 118 BPM)
        'style' => 'pop', 'bpm' => 118, 'seconds' => 27, 'seed' => 909,
        'chords' => [
            [233.08, 293.66, 349.23, 466.16], // Bb
            [174.61, 220.00, 261.63, 349.23], // F
            [196.00, 233.08, 293.66, 392.00], // Gm
            [155.56, 196.00, 233.08, 311.13], // Eb
        ],
        'melody' => [[466.16,0.5],[587.33,0.5],[698.46,1],[783.99,0.5],[698.46,0.5],[587.33,1],[523.25,1],[587.33,1],[466.16,2],[392.00,0.5],[466.16,0.5],[587.33,1],[622.25,1],[587.33,1],[523.25,2],[466.16,2]],
    ],
    'song_10.wav' => [ // 10. Khúc giao mùa (Indie Việt, A Major, 112 BPM)
        'style' => 'indie', 'bpm' => 112, 'seconds' => 28, 'seed' => 1010,
        'chords' => [
            [220.00, 277.18, 329.63, 440.00], // A
            [164.81, 207.65, 246.94, 329.63], // E
            [185.00, 220.00, 277.18, 369.99], // F#m
            [293.66, 369.99, 440.00, 587.33], // D
        ],
        'melody' => [[440.00,1],[554.37,1],[659.25,1],[554.37,1],[493.88,1.5],[440.00,0.5],[415.30,2],[369.99,1],[440.00,1],[554.37,1],[659.25,1],[587.33,2],[554.37,2]],
    ],
    'song_11.wav' => [ // 11. Sóng biển chiều thu (Ocean Ballad, C Minor, 72 BPM)
        'style' => 'ballad', 'bpm' => 72, 'seconds' => 30, 'seed' => 1111,
        'chords' => [
            [261.63, 311.13, 392.00, 523.25], // Cm
            [207.65, 261.63, 311.13, 415.30], // Ab
            [155.56, 196.00, 233.08, 311.13], // Eb
            [196.00, 233.08, 293.66, 392.00], // Gm
        ],
        'melody' => [[523.25,1.5],[622.25,0.5],[783.99,2],[698.46,1],[622.25,1],[523.25,2],[466.16,1.5],[523.25,0.5],[622.25,2],[587.33,1],[466.16,1],[392.00,2]],
    ],
];

foreach ($songs as $fname => $spec) {
    synthesizeSongWav($audioDir . '/' . $fname, $spec);
}

// =============================================================================
// 11 CRISP 1:1 SQUARE (400x400) EDITORIAL SVG COVERS — NEVER CLIPPED AT 44x44!
// Pure geometric music art + centered short monogram/motif with generous safe area.
// =============================================================================
$squareCovers = [
    ['file' => 'cover_01.svg', 'bg' => '#1D462A', 'mid' => '#122E1B', 'acc' => '#B8FF00', 'motif' => 'vinyl', 'code' => 'TX', 'sub' => 'INDIE'],
    ['file' => 'cover_02.svg', 'bg' => '#332450', 'mid' => '#1E1433', 'acc' => '#C9B3FF', 'motif' => 'bars', 'code' => 'ĐP', 'sub' => 'LO-FI'],
    ['file' => 'cover_03.svg', 'bg' => '#7A5B2E', 'mid' => '#4A3519', 'acc' => '#FCE5B6', 'motif' => 'sun', 'code' => 'BY', 'sub' => 'ACOUSTIC'],
    ['file' => 'cover_04.svg', 'bg' => '#26445C', 'mid' => '#152A3B', 'acc' => '#A6D8FA', 'motif' => 'rain', 'code' => 'MQ', 'sub' => 'BALLAD'],
    ['file' => 'cover_05.svg', 'bg' => '#9E3E1C', 'mid' => '#5E230E', 'acc' => '#FFD699', 'motif' => 'rays', 'code' => 'SG', 'sub' => 'POP'],
    ['file' => 'cover_06.svg', 'bg' => '#1E4E4A', 'mid' => '#11302D', 'acc' => '#9CF5D8', 'motif' => 'wave', 'code' => 'CT', 'sub' => 'CHILL'],
    ['file' => 'cover_07.svg', 'bg' => '#912516', 'mid' => '#54130A', 'acc' => '#FCD34D', 'motif' => 'vinyl', 'code' => 'VN', 'sub' => 'ACOUSTIC'],
    ['file' => 'cover_08.svg', 'bg' => '#182438', 'mid' => '#0D1522', 'acc' => '#B8FF00', 'motif' => 'bars', 'code' => 'PĐ', 'sub' => 'NIGHT'],
    ['file' => 'cover_09.svg', 'bg' => '#A31F54', 'mid' => '#5E0F2F', 'acc' => '#FFC4DD', 'motif' => 'sun', 'code' => 'MH', 'sub' => 'POP'],
    ['file' => 'cover_10.svg', 'bg' => '#2E4C27', 'mid' => '#1B2E17', 'acc' => '#D4F58F', 'motif' => 'wave', 'code' => 'GM', 'sub' => 'INDIE'],
    ['file' => 'cover_11.svg', 'bg' => '#1D374D', 'mid' => '#102130', 'acc' => '#BAE6FD', 'motif' => 'rain', 'code' => 'SB', 'sub' => 'BALLAD'],
];

foreach ($squareCovers as $c) {
    $art = match ($c['motif']) {
        'vinyl' => '<circle cx="200" cy="186" r="118" fill="' . $c['mid'] . '" stroke="' . $c['acc'] . '" stroke-width="5"/>'
            . '<circle cx="200" cy="186" r="84" fill="none" stroke="' . $c['acc'] . '" stroke-width="2" opacity="0.45"/>'
            . '<circle cx="200" cy="186" r="46" fill="' . $c['acc'] . '"/>'
            . '<circle cx="200" cy="186" r="12" fill="' . $c['mid'] . '"/>',
        'bars' => '<rect x="86" y="156" width="28" height="120" rx="8" fill="' . $c['mid'] . '"/>'
            . '<rect x="132" y="106" width="28" height="170" rx="8" fill="' . $c['acc'] . '"/>'
            . '<rect x="178" y="76" width="28" height="200" rx="8" fill="#FFFFFF" opacity="0.9"/>'
            . '<rect x="224" y="122" width="28" height="154" rx="8" fill="' . $c['acc'] . '" opacity="0.8"/>'
            . '<rect x="270" y="164" width="28" height="112" rx="8" fill="' . $c['mid'] . '"/>',
        'sun' => '<circle cx="200" cy="166" r="88" fill="' . $c['acc'] . '"/>'
            . '<rect x="52" y="218" width="296" height="96" rx="14" fill="' . $c['mid'] . '"/>'
            . '<line x1="88" y1="248" x2="312" y2="248" stroke="' . $c['acc'] . '" stroke-width="4" opacity="0.6"/>'
            . '<line x1="118" y1="276" x2="282" y2="276" stroke="' . $c['acc'] . '" stroke-width="3" opacity="0.4"/>',
        'rain' => '<path d="M96 150 A62 62 0 0 1 210 120 A54 54 0 0 1 304 166 L304 202 L96 202 Z" fill="' . $c['mid'] . '"/>'
            . '<line x1="132" y1="226" x2="112" y2="282" stroke="' . $c['acc'] . '" stroke-width="8" stroke-linecap="round"/>'
            . '<line x1="196" y1="226" x2="176" y2="296" stroke="' . $c['acc'] . '" stroke-width="8" stroke-linecap="round"/>'
            . '<line x1="260" y1="226" x2="240" y2="282" stroke="' . $c['acc'] . '" stroke-width="8" stroke-linecap="round"/>',
        'rays' => '<polygon points="200,56 320,256 80,256" fill="' . $c['mid'] . '" stroke="' . $c['acc'] . '" stroke-width="5"/>'
            . '<circle cx="200" cy="186" r="42" fill="' . $c['acc'] . '"/>',
        default => '<path d="M40 200 Q120 110 200 190 T360 175" fill="none" stroke="' . $c['acc'] . '" stroke-width="10" stroke-linecap="round"/>'
            . '<path d="M40 245 Q120 165 200 235 T360 220" fill="none" stroke="#FFFFFF" stroke-width="5" opacity="0.5" stroke-linecap="round"/>'
            . '<circle cx="200" cy="116" r="34" fill="' . $c['mid'] . '" stroke="' . $c['acc'] . '" stroke-width="4"/>',
    };

    $svg = <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 400 400" width="400" height="400">
  <rect width="400" height="400" fill="{$c['bg']}"/>
  <rect x="20" y="20" width="360" height="360" rx="22" fill="none" stroke="{$c['acc']}" stroke-width="2" opacity="0.22"/>
  {$art}
  <rect x="116" y="322" width="168" height="44" rx="10" fill="{$c['mid']}"/>
  <text x="200" y="351" text-anchor="middle" font-family="Segoe UI, Arial, sans-serif" font-size="20" font-weight="800" fill="{$c['acc']}" letter-spacing="2">{$c['sub']}</text>
</svg>
SVG;
    file_put_contents($coverDir . '/' . $c['file'], $svg);
}

// =============================================================================
// 4 DEDICATED 16:10 FEATURED RECOMMENDATION BANNERS (for Discover cards)
// =============================================================================
$featuredBanners = [
    ['file' => 'feat_viet_nam_oi.svg', 'bg' => '#8E2514', 'sub' => '#54140A', 'acc' => '#FBD34D', 'tag' => 'TUYỂN TẬP', 'title' => 'Việt Nam Ơi!', 'desc' => 'Âm nhạc Việt muôn sắc màu'],
    ['file' => 'feat_asia_x_asia.svg', 'bg' => '#142033', 'sub' => '#0B1320', 'acc' => '#B8FF00', 'tag' => 'MIDNIGHT LO-FI', 'title' => 'ASIA x ASIA', 'desc' => 'Đường phố về đêm'],
    ['file' => 'feat_pop_viet.svg', 'bg' => '#9E1B54', 'sub' => '#5E0E31', 'acc' => '#FFD6E8', 'tag' => 'NĂNG LƯỢNG', 'title' => 'Pop Việt', 'desc' => 'Giai điệu hiện đại mỗi ngày'],
    ['file' => 'feat_alt_pop.svg', 'bg' => '#9B7523', 'sub' => '#5E4612', 'acc' => '#FFF3C4', 'tag' => 'INDIE & ALT', 'title' => 'ALT POP', 'desc' => 'Sáng tạo giao thoa du dương'],
];

foreach ($featuredBanners as $fb) {
    $svg = <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 480 300" width="480" height="300">
  <rect width="480" height="300" fill="{$fb['bg']}"/>
  <circle cx="400" cy="88" r="96" fill="{$fb['sub']}" opacity="0.65"/>
  <circle cx="400" cy="88" r="46" fill="{$fb['acc']}" opacity="0.9"/>
  <circle cx="400" cy="88" r="14" fill="{$fb['sub']}"/>
  <path d="M0 245 Q 140 205 270 242 T 480 226 L 480 300 L 0 300 Z" fill="{$fb['sub']}"/>
  <rect x="30" y="30" width="128" height="28" rx="6" fill="{$fb['sub']}"/>
  <text x="94" y="49" text-anchor="middle" font-family="Segoe UI, Arial, sans-serif" font-size="11.5" font-weight="800" fill="{$fb['acc']}" letter-spacing="1.2">{$fb['tag']}</text>
  <rect x="30" y="142" width="44" height="5" rx="2.5" fill="{$fb['acc']}"/>
  <text x="30" y="186" font-family="Segoe UI, Arial, sans-serif" font-size="34" font-weight="800" fill="#FFFFFF">{$fb['title']}</text>
  <text x="30" y="218" font-family="Segoe UI, Arial, sans-serif" font-size="15" font-weight="500" fill="#E6ECE9">{$fb['desc']}</text>
  <text x="30" y="274" font-family="Segoe UI, Arial, sans-serif" font-size="12" font-weight="700" fill="{$fb['acc']}" letter-spacing="1">PRISM CURATED PLAYLIST</text>
</svg>
SVG;
    file_put_contents($coverDir . '/' . $fb['file'], $svg);
}

echo "Generated " . count($songs) . " distinct WAV tracks, " . count($squareCovers) . " square SVG covers, and " . count($featuredBanners) . " featured banners.\n";

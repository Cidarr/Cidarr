# Encoding research: per-scene quality, VMAF and our own ffmpeg

Test results from 26 and 27 December 2026. This is a working note.

## Decided on 27 December 2026

- Build Jellyfin's ffmpeg 8.1.3-2 from source with VMAF 3.2.1, instead of ffmpeg 9.1 with our own patches.
- Smart Quality is off for profiles that keep HDR.
- Smart Quality uses VMAF v1 instead of XPSNR. The targets are 90, 93, 95 and 97.

Where the targets come from:

- 95 is the default target in [ab-av1](https://github.com/alexheretic/ab-av1), which also moved to the VMAF v1 models and kept 95. A study by the streaming service Joyn, [reported by Jan Ozer](https://streaminglearningcenter.com/encoding/finding-the-optimal-top-rung-data-rate.html), found that viewers could not tell a VMAF 95 encode from the original.
- 93 is the low end of the 93 to 95 range Ozer recommends for the best version of a stream.
- 90 and 97 are our own choice, about one step below and above. Viewers can't see a difference of 2 points or less, and most notice 6.
- The studies behind 93 to 95 are older than VMAF v1 and used v0.6.1. Netflix says it scaled v1 to mean the same. That held for the animation below, but not for a dark film (see the next table).

Batman Begins (1080p, 10-bit H.265, 2.8 GB) to H.264, five samples of 3 seconds, x264 medium. The size is an estimate for the video of the whole film:

| CRF | VMAF v1 | v0.6.1 | XPSNR | Size |
|---|---|---|---|---|
| 16 | 94.6 | 97.8 | 43.6 | 6.3 GB |
| 19 | 91.6 | 96.9 | 42.5 | 4.0 GB |
| 22 | 88.8 | 95.4 | 41.5 | 2.6 GB |
| 25 | 86.2 | 93.2 | 40.5 | 1.7 GB |

VMAF v1 also counts banding, and its banding measurement doubled between CRF 16 (4.7) and CRF 22 (9.2). v0.6.1 does not measure banding.

Checked by eye on 2026-12-27, with three clips of about 14 seconds. In the dark scenes, CRF 22 showed banding that is not in the original. In the blue sky scene, CRF 22 looked much the same as the original, although VMAF v1 also scored it low (87.4). Decision: keep VMAF v1.

x264's `aq-mode 3`, which gives dark areas more data, does not solve this. At about the same size it scores the same as the default (`aq-mode 1`):

| Scene | Default, CRF 19 | `aq-mode 3`, CRF 20 |
|---|---|---|
| Blue sky | 90.2, 5.9 MB | 90.2, 5.6 MB |
| Dark cave | 87.2, 4.5 MB | 87.1, 4.3 MB |
| Scarecrow | 93.2, 11.6 MB | 93.3, 11.3 MB |

60 fps check (Big Buck Bunny, 6 seconds, x264 medium), because of [a report](https://github.com/Netflix/vmaf/issues/1625) that the 60 fps model scores far too high. That did not happen here:

| CRF | v0.6.1 | v1 | v1 for 60 fps |
|---|---|---|---|
| 18 | 96.4 | 95.8 | 96.4 |
| 23 | 93.7 | 93.2 | 93.8 |
| 28 | 88.6 | 88.6 | 89.2 |
| 33 | 79.5 | 81.5 | 82.2 |
| 38 | 65.5 | 71.4 | 72.1 |

Reasons not to use ffmpeg 9.1, found while preparing the Docker image:

- The standard ffprobe option that would replace `-only_first_vframe` reads one packet. It found no frame in recordings that start in the middle of a stream (MPEG-2, H.264 and H.265 `.ts` files). The 12 test clips did not include such a file.
- Jellyfin's ffmpeg can decode AC-4 audio, which is used in some US broadcasts. ffmpeg 9.1 cannot.
- `tonemapx` and the colour information for HDR-VMAF both needed patches of our own.

## Summary

- **Per-scene quality** only helps with VMAF. With XPSNR, the metric Smart Quality uses today, files got 14 to 18% bigger and the worst scene did not improve.
- **Per-scene with VMAF** makes quality more even. It does not reliably make files smaller.
- **Zones** in x264 and x265 can set the quality per scene in one normal ffmpeg run, without splitting the file.
- **Av1an** gave about the same result as zones, but needs VapourSynth, which Alpine does not package.
- **HDR to SDR** needs Jellyfin's `tonemapx` filter if Dolby Vision Profile 5 must keep working. Plain ffmpeg can convert HDR10, but darker and slower.
- **ffmpeg 9.1 works with `tonemapx` and the newest VMAF.** A trial build gave exactly the same HDR to SDR frames as the ffmpeg we use today.
- **VMAF v2 does not exist.** The newest models are VMAF v1 (June 2026) and HDR-VMAF v1.1.8 (October 2026, not in a VMAF release yet).

## How the tests were done

- Machine: Ryzen 7 5800X, 16 threads, inside the development container. Other work was running at times, so treat speeds as rough.
- Films: Tears of Steel (live action, 1920×800, 24 fps) and Big Buck Bunny (animation, 1080p, 30 fps). Both are open films that were already compressed, like files in a normal library.
- Clips: 70 seconds each. `tosA` starts at 60 s and `tosB` at 400 s in Tears of Steel. `bbbA` starts at 100 s and `bbbB` at 400 s in Big Buck Bunny.
- Encoder: x264, preset medium, High profile, 8-bit, unless noted.
- VMAF model: v0.6.1, unless noted.
- "Worst scene" is the lowest average VMAF of any scene in the clip.

### Limits

- Two films, H.264 only. The gain in H.265 was not measured, only that zones work there.
- VMAF was also the judge, which favours the methods that aim for VMAF.
- Nobody compared the encodes by eye.

## Per-scene quality

### Quality and size at a fixed CRF

| Clip | CRF | Size (MB) | VMAF |
|---|---|---|---|
| tosA | 18 | 37.3 | 96.92 |
| tosA | 21 | 23.6 | 95.48 |
| tosA | 24 | 15.2 | 93.40 |
| tosA | 27 | 10.1 | 90.37 |
| tosB | 18 | 53.4 | 99.06 |
| tosB | 21 | 36.6 | 98.24 |
| tosB | 24 | 24.7 | 96.57 |
| tosB | 27 | 17.2 | 93.44 |
| bbbA | 18 | 32.0 | 97.28 |
| bbbA | 21 | 24.0 | 96.38 |
| bbbA | 24 | 17.9 | 94.80 |
| bbbA | 27 | 12.9 | 92.13 |
| bbbB | 18 | 52.5 | 98.03 |
| bbbB | 21 | 39.0 | 97.30 |
| bbbB | 24 | 28.7 | 96.01 |
| bbbB | 27 | 20.6 | 93.48 |

### Real encodes with a different quality per scene

Each row is compared with CRF 22 on the same clip, at about the same average VMAF.

| Clip | Method | Size | Average VMAF | Worst scene | Spread between scenes (SD) |
|---|---|---|---|---|---|
| tosA | CRF 22 | | 94.88 | 92.6 | 1.24 |
| tosA | Equal VMAF per scene | +6.0% | 94.82 | 94.7 | 0.05 |
| tosA | Equal XPSNR per scene | +13.8% | 94.85 | 92.4 | 1.34 |
| bbbB | CRF 22 | | 96.96 | 93.9 | 1.58 |
| bbbB | Equal VMAF per scene | −7.9% | 96.96 | 95.3 | 0.72 |
| bbbB | Equal XPSNR per scene | +18.3% | 96.91 | 92.1 | 2.19 |

### Estimates for all 65 scenes

These are calculated from the fixed-CRF encodes above, not from real encodes. The real encodes landed within 2 percentage points of the estimates. All are compared with CRF 22 (average VMAF 96.30, worst scene 92.5).

| Method | Size | Average VMAF | Worst scene |
|---|---|---|---|
| Equal XPSNR per scene | +14.3% | 96.30 | 91.2 |
| Half-strength XPSNR adjustment | +3.5% | 96.30 | 93.3 |
| Equal VMAF per scene | +1.2% | 96.30 | 94.9 |
| Raise only scenes more than 2 points below average | +1.7% | 96.39 | 94.3 |
| Best possible size, with perfect knowledge of every scene | −7.7% | 96.31 | 92.6 |

At CRF 20 and CRF 24 the best possible size was −8.9% and −4.1%.

XPSNR fails here because its scores cannot be compared between scenes. The correlation between a scene's XPSNR and its VMAF at CRF 22 was 0.20.

### Batman Begins with VMAF v1 (2026-12-27)

24 pieces of 6 seconds, spread evenly over the film (31 shots), x264 medium. Each piece was encoded at CRF 16, 19, 22, 25 and 28 and scored with VMAF v1. The values in between are interpolated, and the size is an estimate for the video of the whole film. CRF stays between 16 and 28.

| Target | One CRF for the film | Size | Worst shot | CRF per shot: size | Worst shot |
|---|---|---|---|---|---|
| 95 | 16 | 5.8 GB | 93.1 | 4.9 GB (−16%) | 93.1 |
| 93 | 18 | 4.3 GB | 90.8 | 3.9 GB (−10%) | 93.0 |
| 90 | 22 | 2.4 GB | 86.5 | 2.4 GB (−1%) | 90.0 |

"One CRF" is the highest whole CRF whose average reaches the target, as Smart Quality picks it. At target 95, 13 of the 31 shots needed CRF 16, the lowest allowed.

Check with real encodes that use zones, on half of the pieces:

| Method | Estimate | Real | Real average | Real worst shot |
|---|---|---|---|---|
| CRF 16 | 47.9 MB | 48.4 MB | 95.4 | 93.8 |
| Per shot, 95 | 42.4 MB | 42.9 MB | 95.0 | 93.4 |
| Per shot, 93 | 32.5 MB | 32.9 MB | 93.3 | 92.7 |

Time on this machine: scoring one CRF value for the whole film would take about 50 minutes, and encoding it about 45 minutes. Measuring every second of the film at three CRF values would add almost 5 hours. Not compared by eye.

### How Rabbit Encoder does it (read on 2026-12-27)

[Rabbit Encoder](https://github.com/Rabbit-Company/RabbitEncoder) is an AV1 encoder with a web dashboard. Its "Rabbit Boost" (`src/boost/` in `reference/RabbitEncoder`) sets a CRF per scene like this:

1. One fast encode of the whole film. The keyframes of that encode are the scenes.
2. Score every 6th frame with SSIMULACRA2, with at least 8 frames per scene. The code says this stays within 0.75 CRF of scoring every frame.
3. Take the 15th percentile of each scene, so the weaker frames count.
4. Scenes below the film's average get a lower CRF and scenes above it a higher one, at most 5 either way.
5. One final encode with zones.

It has a "dark-aware" option that also scores each frame with the dark parts brightened, and keeps the lower score.

The current Av1an (`main`, a rewrite) supports VMAF, SSIMULACRA2, Butteraugli, XPSNR and CVVDP. The older version tested above is now the `v0` branch.

### Built: split and join (2026-12-27)

The per-scene mode follows the old Av1an (0.6.0, branch `v0`), not the October 2026 rewrite. Av1an's core is GPL-3.0 and Cidarr is MIT, so none of its code is used.

1. [av-scenechange](https://crates.io/crates/av-scenechange) finds the scenes. Av1an uses the same detector, with the same settings: at least 24 frames and at most 10 seconds per scene. It has a permissive licence (MIT, BSD-2-Clause and ISC). It handles about 130 frames of 1080p video per second on 16 threads, so a two-hour film takes over 20 minutes.
2. Cidarr measures how many scenes to encode at once, by adding one until the gain is less than 5%.
3. It encodes every whole scene up to 4 times at CRF 5 to 35 with the profile's own preset, and scores it with VMAF v1. The score is the plain average of all frames. A score within 1 point of the target ends the search.
4. It keeps the best encode of each scene, with one keyframe at the start.
5. It joins the scenes without re-encoding.

What Cidarr does differently from Av1an 0.6.0:

| | Cidarr | Av1an 0.6.0 |
| --- | --- | --- |
| Test preset | The profile's own (Av1an's `copy` option) | Medium for x264, then a final encode |
| Scene score | Average (Av1an's `mean` option) | Worst 1% of frames |
| CRF range | 5 to 35 | 15 to 35 |
| Order | As in the film | Longest scenes first |
| Scenes at once | Measured | Processor threads divided by 8, limited by memory |

One dark minute of Batman Begins (1,499 frames, 1080p, 12 scenes, target 95, 16 threads, preset medium):

| | Whole scenes, average (built) | Middle 25%, root mean square (tried and dropped) |
| --- | --- | --- |
| CRF | 12.5 to 21 | 12.5 to 22.5 |
| Size (the original is 21.9 MB) | 39.9 MB | 41.2 MB |
| VMAF of the whole minute | 95.2 | 95.2 |
| Lowest and highest scene | 94.4 and 95.8 | 93.3 and 96.1 |
| Encoding | 87 s with 4 scenes at once | 57 s with 2 scenes at once |

The rewrite of Av1an tests only the middle 25% of a scene. That is faster, but it can miss: one scene scored 95.5 in the middle and 93.3 as a whole.

The measured number of scenes at once was 2 in one run and 4 in the other, on the same machine and the same video.

### Zones in x264 and x265

A zone takes a frame range and a bitrate factor. For a CRF change, the factor is `b = 2^((base CRF − scene CRF) / 6)`. Fractional CRF values work.

```
-x264-params "zones=0,239,b=1.2688/240,479,b=0.7179"
-x265-params "zones=0,239,b=1.2688/240,479,b=0.7179"
```

| Test (second half of a 20 s clip) | Real CRF 28 | CRF 22 with a zone for 28 |
|---|---|---|
| x264 | 413,947 bytes | 413,078 bytes |
| x265 | 390,778 bytes | 389,715 bytes |

**x265 crashes with many zones.** `x265_param2string` reserves 64 bytes per zone but writes up to 67 when frame numbers have six digits, so it writes past its buffer. With six-digit frame numbers 800 zones worked and 1,000 crashed. A cap of 500 stays inside the buffer. x264 handled 3,000 zones.

## Av1an

Av1an 0.6.0 (a build from the day before the release), on 70 seconds of Tears of Steel from 60 s, with x264 medium. The clip was cut by stream copy, so its frames differ slightly from `tosA`.

| Method | Size (MB) | Average VMAF | Worst scene | Time |
|---|---|---|---|---|
| CRF 18 | 37.81 | 96.89 | 94.1 | 12 s |
| CRF 21 | 23.95 | 95.44 | 92.4 | 11 s |
| CRF 22 | 20.64 | 94.84 | 91.8 | 12 s |
| CRF 23 | 17.84 | 94.14 | 91.1 | 10 s |
| Av1an, target 94.4 to 95.2, average | 21.73 | 94.87 | 93.8 | 95 s |
| Av1an, target 94 to 96, default (worst 1% of frames) | 39.63 | 97.00 | 95.1 | 107 s |

- Av1an ran in a sandbox that slows it down, so its times are too high.
- It needs VapourSynth, which Alpine does not package. The official image is about 800 MB and amd64 only.
- The development version (1.0.0-unstable) has different options and failed on 8-bit x264: "reference is 10-bit but the encoded output is 8-bit".

## HDR to SDR without Jellyfin

Cdarr v2 did this with plain ffmpeg (`app/Jobs/EncodeVideo.php` in `v2-legacy`): `zscale` to linear light, `tonemap=hable`, then `zscale` to BT.709. It did not handle Dolby Vision separately. Cdarr v1 had no HDR handling. Converterr uses the same recipe as v2. Jellyfin falls back to a similar recipe when `tonemapx` is missing, but not for Dolby Vision.

Tested with Jellyfin's 1080p60 test videos, 240 frames each. These are computer-generated patterns, so they show brightness, colour and speed, not how a film looks.

| Method | HDR10 | Dolby Vision 8.1 | Dolby Vision 5 |
|---|---|---|---|
| `tonemapx` (Jellyfin ffmpeg 8.1.3, used today) | 354 fps | 315 fps | 182 fps, right colours |
| v2 recipe (ffmpeg 9.1) | 68 fps, darker | 70 fps, darker | fails with an error |
| `scale` with `intent=perceptual` (ffmpeg 9.1) | 106 fps, darker | 96 fps, slightly darker | **wrong colours, no error** |

Average brightness on the HDR10 clip at 5 s (0 to 255 scale): `tonemapx` 109, v2 recipe 90, `scale` 92.

Cidarr uses two things that plain ffmpeg lacks (later testing also found AC-4 decoding, see the decision at the top):

- `tonemapx`, for HDR and Dolby Vision to SDR.
- ffprobe's `-only_first_vframe`. Plain ffprobe with `-read_intervals '%+#1'` gave the same pixel format, interlacing, frame type, transfer and side data types on 12 of 12 test clips, but it fails on recordings that start mid-stream.

## Which ffmpeg

| Option | VMAF | `tonemapx` | Intel and AMD encoding | arm64 |
|---|---|---|---|---|
| Alpine's jellyfin-ffmpeg 8.1.3 (today) | no | yes | yes | yes |
| `mwader/static-ffmpeg` 9.1 | yes | no | no | yes |
| Our own build from Jellyfin's source, 8.1.3-2 | yes | yes | yes, not tested on a GPU | not tested |
| Our own build from ffmpeg 9.1 with `tonemapx` added | yes, including HDR | yes | left out of the trial build | not tested |

The build from Jellyfin's source took 293 seconds in a sandbox. Its ffmpeg binary is 35.6 MB, against 32.8 MB today.

## VMAF versions

- **v0.6.1**: the classic model and the default in most tools.
- **v1.0.16**: released in June 2026 with libvmaf 3.2.0. Netflix says it is more accurate. It also detects banding. It has 1080p, phone, 4K and high frame rate versions. Scores differ from v0.6.1, so targets have to be chosen again. An open issue reports far too high scores from the high frame rate model ([Netflix/vmaf #1625](https://github.com/Netflix/vmaf/issues/1625)).
- **HDR-VMAF v1.1.8**: added to the main branch in October 2026, after the latest release (3.2.1, September 2026). It supports PQ, which covers HDR10. It has to be built with zimg, and ffmpeg has to pass the colour information along. ffmpeg 9.1 does not do that yet; the change is in ffmpeg's development version ([commit 58584087cf](https://github.com/FFmpeg/FFmpeg/commit/58584087cf)).

## Trial build: ffmpeg 9.1 with `tonemapx` and HDR-VMAF

Built on Alpine for amd64, with x264, x265, dav1d, zimg and libvmaf from its main branch (17 December 2026). The ffmpeg binary is 33.1 MB. Hardware encoders were left out to keep the build small.

What had to be added to plain ffmpeg 9.1:

- Jellyfin patch `0053` (the `tonemapx` filter). Its large source files apply unchanged. Six small edits in `configure`, two Makefiles and `allfilters.c` had to be made by hand, because the lines around them changed.
- The `colorspace.c` and `colorspace.h` parts of Jellyfin patch `0004`, which hold the Dolby Vision helpers. These apply unchanged.
- ffmpeg's own later change that passes colour information to VMAF.

Results:

| Check | Result |
|---|---|
| `tonemapx` on HDR10 | 240 of 240 frames identical to today's ffmpeg |
| `tonemapx` on Dolby Vision 8.1 | 240 of 240 frames identical |
| `tonemapx` on Dolby Vision 5 | 240 of 240 frames identical |
| HDR-VMAF, x265 CRF 18 | 95.8 |
| HDR-VMAF, x265 CRF 28 | 86.7 |
| HDR-VMAF, x265 CRF 38 | 68.6 |

Not tested: arm64, Intel and AMD encoding, HLG, and the whole Cidarr test suite against this build.

## Open questions

- Which VMAF targets should replace the current XPSNR targets? VMAF v1 scores differ from v0.6.1, and all per-scene tests above used v0.6.1.
- What should Smart Quality use for HLG? HDR-VMAF in ffmpeg supports PQ only.
- Does the per-scene gain hold for H.265 and for files from a real library?

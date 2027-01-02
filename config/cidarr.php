<?php

return [

    'version' => env('CIDARR_VERSION', 'dev'),

    'github_repository' => 'Cidarr/Cidarr',

    'image_repository' => 'cidarr/cidarr',

    'image_digest' => env('CIDARR_IMAGE_DIGEST'),

    'cloud_worker' => resource_path('cloudflare/worker.js'),

    'config_folder' => '/config',

    'ffmpeg_version' => '8.1',

    'ffmpeg' => '/usr/lib/jellyfin-ffmpeg/ffmpeg',

    'ffprobe' => '/usr/lib/jellyfin-ffmpeg/ffprobe',

    'devices' => '/dev',

    'graphics_cards' => '/sys/class/drm',

    'vmaf' => '/usr/bin/vmaf',

    'av_scenechange' => '/usr/bin/av-scenechange',

];

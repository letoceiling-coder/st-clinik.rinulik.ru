<?php

return [

    'disk' => env('CLINIC_PHOTOS_DISK', 'media'),

    'styles' => [
        'light' => [
            'label' => 'Светлая',
            'prompt' => 'bright airy modern dental clinic, white walls, pale birch wood, soft diffused daylight from large windows, small accents of fresh lime green color (#caf65a), calm scandinavian minimalism, high-key light, soft shadows',
        ],
        'warm' => [
            'label' => 'Тёплый премиум',
            'prompt' => 'boutique premium dental clinic, warm oak wood panels, beige and sand tones, brushed brass details, soft warm evening light, indirect cove lighting, cosy luxury hotel atmosphere, a single lime green accent',
        ],
        'studio' => [
            'label' => 'Студийная',
            'prompt' => 'ultra clean contemporary dental clinic, seamless light grey surfaces, rounded forms, even softbox studio lighting, graphic composition with lots of negative space, one bold lime green (#caf65a) accent element, magazine editorial look',
        ],
    ],

    'shots' => [
        'reception' => ['kind' => 'interior', 'prompt' => 'reception lobby with a curved reception desk and comfortable waiting chairs'],
        'room' => ['kind' => 'office', 'prompt' => 'dental treatment room with a modern dental chair and overhead dental lamp'],
        'detail' => ['kind' => 'equipment', 'prompt' => 'close-up of dental instruments neatly arranged on a tray next to the dental chair, shallow depth of field'],
        'hall' => ['kind' => 'interior', 'prompt' => 'corridor with glass doors to treatment rooms and green plants'],
    ],

    'common' => ', photorealistic architectural interior photography, 35mm lens, eye level, sharp focus, no people, no text, no letters, no logos, no magazines, clean and tidy',
    'negative' => 'text, letters, logo, watermark, magazine, people, faces, blurry, distorted, clutter, dark, dirty',
    'aspect' => '4:3',
    'resolution' => '1K',
    'max_width' => 1200,
    'webp_quality' => 80,
    'thumb_width' => 640,
    'thumb_quality' => 76,
    'default_style' => 'light',

];

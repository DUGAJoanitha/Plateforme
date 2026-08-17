<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Module IA (AIService) — Gemini est essayé en priorité s'il est configuré,
    // avec repli sur OpenAI, puis sur le mode "rule-based" si aucune clé n'est présente.
    'gemini' => [
        'key' => env('GOOGLE_GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-flash-latest'),
    ],

    'openai' => [
        'key' => env('OPENAI_API_KEY'),
    ],

    // Module 4 (vision par ordinateur anti-fraude) — microservice de
    // détection d'objets, typiquement un YOLOv8 exposé en HTTP. Optionnel :
    // s'il n'est pas configuré, AIService retombe sur le modèle de vision
    // généraliste (Gemini/OpenAI) déjà utilisé par le reste du module, et
    // en l'absence de celui-ci sur le mode démo (aucun comptage inventé).
    //
    // Contrat attendu (POST multipart, champ de fichier `image`) :
    //   { "persons": 12, "faces": [{"x":0.11,"y":0.24,"w":0.06,"h":0.09}] }
    // `persons` = nombre de personnes détectées ; `faces` = boîtes de visages
    // en coordonnées NORMALISÉES (0-1, origine en haut à gauche), utilisées
    // pour le floutage RGPD (App\Services\FaceBlurService).
    'vision' => [
        'detector_url' => env('VISION_DETECTOR_URL'),
        'detector_token' => env('VISION_DETECTOR_TOKEN'),
        'detector_timeout' => (int) env('VISION_DETECTOR_TIMEOUT', 30),
    ],

];

<?php

/*
| File Hub: the company document library (app/FileHub, the File Hub page).
| Files live on a private disk outside the web root and are only ever served
| through FileHubController, which checks permissions on every request.
*/
return [
    'disk' => env('FILE_HUB_DISK', 'file_hub'),

    // Largest single upload, in megabytes. PHP's upload_max_filesize and
    // post_max_size (docker/php.ini: 64M) must be at least this large.
    'max_upload_mb' => (int) env('FILE_HUB_MAX_UPLOAD_MB', 50),

    // Files per upload request (the page sends one file per request).
    'max_files_per_upload' => 20,

    // What may be uploaded. Anything else is refused, whatever its MIME type says.
    'allowed_extensions' => [
        'pdf',
        'doc', 'docx', 'rtf', 'odt',
        'xls', 'xlsx', 'ods', 'csv', 'tsv',
        'ppt', 'pptx', 'odp',
        'txt', 'md', 'log', 'json',
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'heic', 'bmp', 'svg',
        'zip',
        'mp4', 'mov', 'mp3', 'm4a', 'wav',
    ],

    // Previews
    'preview' => [
        'max_spreadsheet_rows' => 500,
        'max_spreadsheet_columns' => 40,
        'max_sheets' => 12,
        'max_text_bytes' => 512 * 1024,
        // Files larger than this are not parsed for a spreadsheet/Word preview.
        'max_parse_mb' => 15,
    ],

    // Where `file-hub:backup` copies stored files. Blank = storage/app/backups/file-hub.
    'backup_path' => env('FILE_HUB_BACKUP_PATH', ''),
];

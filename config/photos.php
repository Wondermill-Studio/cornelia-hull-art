<?php

/*
 * The photo pipeline (plan section 6; D-039, D-075, D-076, D-081). Every
 * limit is here, read from the environment where a host might need a
 * different value. None of the defaults has been verified on Hostinger
 * (docs/hosting-verification.md); they were measured in the dev container.
 *
 * Where the files live is in config/filesystems.php: the disks named below.
 */

return [

    /*
     * The disks. `originals` (private) keeps each source photograph byte for
     * byte and is never written over or deleted by the application.
     * `derivatives` (private) holds the generated WebP sizes. `public` holds
     * the copies of the sizes of published photographs, under
     * `public_directory/{token}/`, and nothing else of ours. `temp` is
     * scratch space that the clean-up command empties.
     */
    'disks' => [
        'originals' => 'originals',
        'derivatives' => 'derivatives',
        'public' => 'public',
        'temp' => 'photo-temp',
    ],

    // The folder on the public disk that PhotoPublisher owns entirely.
    'public_directory' => 'photos',

    /*
     * The sizes made from every photograph, as name => longest side in
     * pixels (D-075). A photograph is fitted inside the bound: never
     * cropped, never distorted, never enlarged. These are the whole
     * photographs the artwork page, the zoom and the share image show.
     * Names are used in file names and addresses; change the bounds
     * freely, then run `php artisan photos:regenerate --all`.
     */
    'sizes' => [
        'thumbnail' => (int) env('PHOTOS_SIZE_THUMBNAIL', 480),
        'gallery' => (int) env('PHOTOS_SIZE_GALLERY', 1200),
        'full' => (int) env('PHOTOS_SIZE_FULL', 2400),
    ],

    /*
     * An authored thumbnail (D-215; docs/plans/thumbnail-authoring.md): the
     * part of one photograph she chose to stand for a piece in lists, cut
     * from the source and made at these widths, as name => pixels wide.
     * The only pictures that are cropped, and only by her; never distorted
     * or enlarged (a crop narrower than a width keeps its own size), and
     * never masked: a mask is applied by the page. Change the widths
     * freely, then run `php artisan photos:regenerate --all`.
     */
    'thumbnails' => [
        'widths' => [
            'small' => (int) env('PHOTOS_THUMBNAIL_SMALL', 320),
            'medium' => (int) env('PHOTOS_THUMBNAIL_MEDIUM', 640),
            'large' => (int) env('PHOTOS_THUMBNAIL_LARGE', 960),
        ],
    ],

    // WebP quality, 1 to 100.
    'webp_quality' => (int) env('PHOTOS_WEBP_QUALITY', 82),

    'upload' => [
        // The largest file accepted, in bytes (plan target 25 MB; the largest
        // existing photograph is 12.5 MB). PHP's upload_max_filesize and
        // post_max_size, and the web server's own body limit, must allow it.
        'max_bytes' => (int) env('PHOTOS_MAX_BYTES', 25 * 1024 * 1024),

        // The most pixels a photograph may decode to (target 60 megapixels),
        // checked from the file's header before it is decoded.
        'max_pixels' => (int) env('PHOTOS_MAX_PIXELS', 60_000_000),

        // The longest side accepted, in pixels. ImageMagick's own policy in
        // the dev container stops at 16000.
        'max_side' => (int) env('PHOTOS_MAX_SIDE', 16_000),

        // Accepted kinds, decided by the file's leading bytes, never its name.
        'accepted' => ['jpeg', 'png', 'webp'],

        // How long an upload ticket stays usable, in seconds. It must cover
        // sending the largest file on a slow connection: the ticket is
        // checked when the whole file has arrived.
        'ticket_seconds' => (int) env('PHOTOS_TICKET_SECONDS', 900),

        // Requests per minute: tickets per person, uploads per network address.
        'tickets_per_minute' => (int) env('PHOTOS_TICKETS_PER_MINUTE', 60),
        'uploads_per_minute' => (int) env('PHOTOS_UPLOADS_PER_MINUTE', 60),

        /*
         * The check that a PNG or WebP decodes runs inside the upload
         * request only up to this many pixels; a larger one is decoded first
         * by the queued job, which marks it failed, visibly, if it cannot be.
         * JPEG is always checked in the request, cheaply, at 1/8 scale.
         */
        'decode_check_max_pixels' => (int) env('PHOTOS_DECODE_CHECK_MAX_PIXELS', 30_000_000),

        /*
         * Storing and recording one upload run under a lock on its upload
         * id, so two sendings of it at once keep one source. The lock lasts
         * at most `lock_seconds`; a second sending waits up to
         * `lock_wait_seconds` for it, then is asked to try again.
         */
        'lock_seconds' => (int) env('PHOTOS_UPLOAD_LOCK_SECONDS', 300),
        'lock_wait_seconds' => (int) env('PHOTOS_UPLOAD_LOCK_WAIT_SECONDS', 30),
    ],

    /*
     * One conversion: the image library's limits (ImageMagick's own
     * resource limits, which are separate from PHP's memory_limit). Beyond
     * `memory_bytes` ImageMagick moves pixels to memory-mapped files, then
     * to disk, up to `disk_bytes`. A limit above the host's ImageMagick
     * policy is lowered to the policy. No time limit is given to the
     * library: its clock runs for the whole process, not per image. The
     * job's timeout (below) bounds a conversion. `area_pixels`, `width_pixels`
     * and `height_pixels` bound the image the library will hold, whatever
     * the file's header claimed: beyond the width or height it refuses
     * ("too big"); beyond the area it moves pixels out of memory.
     */
    'conversion' => [
        'area_pixels' => (int) env('PHOTOS_CONVERSION_AREA_PIXELS', env('PHOTOS_MAX_PIXELS', 60_000_000)),
        'width_pixels' => (int) env('PHOTOS_CONVERSION_WIDTH_PIXELS', env('PHOTOS_MAX_SIDE', 16_000)),
        'height_pixels' => (int) env('PHOTOS_CONVERSION_HEIGHT_PIXELS', env('PHOTOS_MAX_SIDE', 16_000)),
        'memory_bytes' => (int) env('PHOTOS_CONVERSION_MEMORY_BYTES', 256 * 1024 * 1024),
        'map_bytes' => (int) env('PHOTOS_CONVERSION_MAP_BYTES', 512 * 1024 * 1024),
        'disk_bytes' => (int) env('PHOTOS_CONVERSION_DISK_BYTES', 1024 * 1024 * 1024),
        'threads' => (int) env('PHOTOS_CONVERSION_THREADS', 1),
    ],

    /*
     * The queued job that makes the sizes. `timeout` must be shorter than
     * the queue connection's retry_after (config/queue.php,
     * DB_QUEUE_RETRY_AFTER), or a slow job is started a second time.
     */
    'generation' => [
        'queue' => env('PHOTOS_QUEUE', 'default'),
        'tries' => (int) env('PHOTOS_GENERATION_TRIES', 3),
        'backoff_seconds' => [10, 60],
        'timeout' => (int) env('PHOTOS_GENERATION_TIMEOUT', 80),
    ],

    // Files on the temp disk older than this are removed by photos:clean-temp.
    'temp_lifetime_hours' => (int) env('PHOTOS_TEMP_LIFETIME_HOURS', 24),

    // Label suggestions offered beside the free-text label field.
    'label_suggestions' => ['Front', 'Reverse', 'Detail', 'Side', 'Top', 'Scale', 'Framed'],

    'label_max' => 100,
    // A photograph's public caption (D-241); the column holds 200.
    'caption_max' => 200,
    'alt_text_max' => 1000,
];

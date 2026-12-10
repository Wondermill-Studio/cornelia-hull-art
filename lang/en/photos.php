<?php

/*
 * What the studio says about photographs (plan section 6, "Uploads"). Plain
 * words, written for Cornelia: what happened, and what to do instead.
 */

return [

    'refused' => [
        'heic' => "This is a HEIC photo (the kind iPhones and some Android phones take), which the studio can't read yet. On the phone, share it as 'Most compatible' or as a JPEG, and add that instead.",
        'avif' => "This photo is in the AVIF format, which the studio can't read yet. Save it as a JPEG and add that instead.",
        'raw' => "This is a camera's RAW file, which the studio can't read. Export it from your photo program as a JPEG, and add that instead.",
        'tiff' => "This is a TIFF file, which the studio can't read. Save it as a JPEG, and add that instead.",
        'psd' => "This is a Photoshop file, which the studio can't read. Save it from Photoshop as a JPEG, and add that instead.",
        'pdf' => 'This is a PDF document, not a photo. Add the photo itself, as a JPEG, PNG or WebP file.',
        'svg' => "This is an SVG drawing, which the studio doesn't accept for photos. Add a JPEG, PNG or WebP photo instead.",
        'video' => 'This is a video. The studio takes photos only: a JPEG, PNG or WebP file.',
        'gif' => "This is a GIF, which the studio doesn't accept for photos. Add a JPEG, PNG or WebP photo instead.",
        'bmp' => "This is a BMP image, which the studio can't read. Save it as a JPEG or PNG, and add that instead.",
        'unknown' => "The studio can't tell what this file is. Add a photo saved as a JPEG, PNG or WebP file.",
        'empty' => 'This file is empty. Please choose the photo again.',
        'too_large' => 'This photo is too large: :size. The studio takes photos up to :limit. Save a smaller copy and add that instead.',
        'too_large_unknown' => 'This photo is too large. The studio takes photos up to :limit. Save a smaller copy and add that instead.',
        'too_many_pixels' => 'This photo has too many pixels (:pixels megapixels). The studio takes up to :limit megapixels. Save a smaller copy and add that instead.',
        'too_long' => 'This photo is too long on one side (:side pixels). The studio takes up to :limit pixels. Save a smaller copy and add that instead.',
        'unreadable' => 'This photo could not be read. The file may be damaged or only partly copied. Try saving it again, or choose another copy.',
        'not_sent' => 'The photo did not arrive. Please try again.',
        'ticket' => 'This upload could not be checked. Please add the photo again.',
        'ticket_used' => 'This upload was already used for a different file. Please add the photo again.',
        'not_allowed' => "You can't add photos here any more. Sign in again, or ask the person who looks after the site.",
        'owner_gone' => 'This piece is in the trash, so photos cannot be added to it. Restore it first.',
    ],

    'failed' => [
        'unreadable' => "This photo couldn't be prepared: the file could not be read. The photo you added is kept safe. Try again, or add another copy of it.",
        'too_big' => "This photo couldn't be prepared: it needs more memory than the site has. The photo you added is kept safe. Try again later, or add a smaller copy.",
        'missing' => "This photo couldn't be prepared: its file is missing. Ask the person who looks after the site.",
        'other' => "This photo couldn't be prepared. The photo you added is kept safe. Try again.",
    ],

    // New sizes could not be made; the photo keeps the ones it had.
    'kept' => [
        'unreadable' => "New sizes of this photo couldn't be made: the file could not be read. It keeps the sizes it had, which are still in use. Try again, or add another copy of it.",
        'too_big' => "New sizes of this photo couldn't be made: it needs more memory than the site has. It keeps the sizes it had, which are still in use. Try again later.",
        'missing' => "New sizes of this photo couldn't be made: its file is missing. It keeps the sizes it had, which are still in use. Ask the person who looks after the site.",
        'other' => "New sizes of this photo couldn't be made. It keeps the sizes it had, which are still in use. Try again.",
    ],

    // The authored thumbnail of a piece (the studio's thumbnail field).
    'thumbnail' => [
        'failed' => [
            'unreadable' => "The thumbnail couldn't be made: the photo's file could not be read. The site shows the piece's first photo meanwhile. Try again, or choose another photo.",
            'too_big' => "The thumbnail couldn't be made: it needs more memory than the site has. The site shows the piece's first photo meanwhile. Try again later.",
            'missing' => "The thumbnail couldn't be made: the photo's file is missing. The site shows the piece's first photo meanwhile. Ask the person who looks after the site.",
            'other' => "The thumbnail couldn't be made. The site shows the piece's first photo meanwhile. Try again.",
        ],
        'kept' => [
            'unreadable' => "The new thumbnail couldn't be made: the photo's file could not be read. The site keeps showing the earlier one. Try again, or choose another photo.",
            'too_big' => "The new thumbnail couldn't be made: it needs more memory than the site has. The site keeps showing the earlier one. Try again later.",
            'missing' => "The new thumbnail couldn't be made: the photo's file is missing. The site keeps showing the earlier one. Ask the person who looks after the site.",
            'other' => "The new thumbnail couldn't be made. The site keeps showing the earlier one. Try again.",
        ],
        'not_failed' => 'The thumbnail is not waiting to be tried again.',
    ],

    'duplicate' => 'This piece already has this photo. Keep both?',

    'refusals' => [
        'conflict' => 'This was changed somewhere else.',
        'not_in_order' => 'The order sent does not match the photos of this piece.',
        'not_removed' => 'This photo is not removed, so there is nothing to restore.',
        'already_removed' => 'This photo is already removed.',
        'replacement' => 'The new photo must be one added to the same piece, not removed, and not this one.',
        'replaced_removed' => 'A removed photo cannot be replaced. Restore it first.',
        'not_failed' => 'This photo is not waiting to be tried again.',
        'missing_size' => 'This size of the photo is not ready.',
    ],
];

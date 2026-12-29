<?php

return [
    /*
    | Extra blocked words (any language). Somali and Amharic entries need native-speaker review
    | before they are added here, so this starts empty.
    */
    'words' => [],

    /*
    | Real names or words that contain a blocked word and must stay allowed (e.g. "Nazir" contains
    | "nazi"). They are taken out before the check, so a rude word next to them is still caught.
    */
    'allowed' => [],
];

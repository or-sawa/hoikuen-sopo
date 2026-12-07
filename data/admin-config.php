<?php
if (realpath(isset($_SERVER['SCRIPT_FILENAME']) ? $_SERVER['SCRIPT_FILENAME'] : '') === realpath(__FILE__)) {
    http_response_code(404);
    exit;
}
return '$2y$10$x6o46WfQW2sd.hbQy.REpuyDfsFpPTUGs4qy68nH3Lr7Nupuy8uZi';

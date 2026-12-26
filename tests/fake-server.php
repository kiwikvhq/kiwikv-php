<?php

// A stand-in for the API, run by FakeServer with PHP's own web server. It
// writes down each call, then gives the answer waiting for it.

$dir = getenv('FAKE_DIR');
$headers = [];
foreach (getallheaders() as $name => $value) {
    $headers[strtolower($name)] = $value;
}
$call = ['method' => $_SERVER['REQUEST_METHOD'], 'path' => $_SERVER['REQUEST_URI'], 'headers' => $headers, 'body' => base64_encode(file_get_contents('php://input'))];
file_put_contents("$dir/calls", json_encode($call) . "\n", FILE_APPEND);

$answers = json_decode(file_get_contents("$dir/answers"), true);
$answer = count($answers) > 1 ? array_shift($answers) : $answers[0]; // the last one repeats
file_put_contents("$dir/answers", json_encode($answers));

header_remove();
ini_set('default_mimetype', '');
http_response_code($answer[0]);
foreach ($answer[1] as $name => $value) {
    header("$name: $value");
}
echo base64_decode($answer[2]);

<?php
include 'ChatGPT.php';

$prompt = !empty($_GET['prompt']) ? $_GET['prompt'] : '';
$key = !empty($_GET['key']) ? $_GET['key'] : ChatGPT::query( "What is the visible key element of " . $prompt . " (one word answer)");

$basePrompt = "Create an image of a vibrant, full-leaved tree in bright sunlight against a clear blue sky. 
The tree is situated on top of a neatly trimmed grass edge that runs along a concrete wall. 
Below the wall, in a cutaway section, show a stylized,
with white branching roots spreading out from the base of the tree. 
The soil cutaway is in the shape of a triangle, revealing the hidden underground part of the tree. 
The atmosphere should be serene, with a contrast between the natural greenery and the gray concrete, 
emphasizing the hidden complexities of nature.";

$basePrompt2 = "Create an image of a small black and white puppy in a room with wooden flooring. 
The puppy is facing away from the camera, and its tail is pointing upwards. 
The sign is slightly tilted and partially covering the puppy. 
The room has white walls and the lighting is soft and natural, suggesting an indoor environment during the day.";

$basePrompt3 = "Create an image of a single red sailboat on a calm blue ocean. 
The sky should be clear with a few scattered clouds, and the sun should be shining, casting reflections on the water. 
The sail should be large and filled with wind, appearing against the blue backdrop of the sky and sea. 
The horizon should be visible in the distance, showing the vastness of the ocean. 
The sailboat should be centered in the frame, making it the focal point of the peaceful seascape. 
Use a high-resolution format for a detailed and clear image.";

$key = "There is a flat bright red filled square replacing ".$key." of " . $prompt . " with the white pictogram of ".$key;
//$prompt = rand(0, 3) % 2 ? $prompt . " with white pictogram of " . $key : $prompt;
$query = [];
$query[] = "Rewrite following image prompt using " . $prompt . " removing everything about tree and soil: " . $basePrompt;
$query[] = "Rewrite following image prompt using " . $prompt . " removing everything about puppy: " . $basePrompt2;
$query[] = "Rewrite following image prompt using " . $prompt . " replacing everything about sailboat: " . $basePrompt3;
$newPrompt = ChatGPT::query( $query[rand(0,2)]) . $key;
$json = ChatGPT::imageCreate($newPrompt . $key);

//echo $newPrompt . "<br><a href='". $json->data[0]->url ."' target='_blank'>link</a><br>";
//echo "<img src='". $json->data[0]->url ."' />";

$file = file_get_contents($json->data[0]->url);
file_put_contents('dumps/'.time().'.png', $file);
file_put_contents('logs/prompts.log', "\n" . time().' ' . date('Y-m-d H-i-s') . ' ' . json_encode([
        'prompt' => $prompt,
        'key' => $key,
        'newPrompt' => $newPrompt,
        'response' => $json
    ], JSON_PRETTY_PRINT), FILE_APPEND);
header('Content-Type: image/png');
echo $file;
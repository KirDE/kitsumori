<?php

class Instagram {

    public function download($url) {
        $api_url = 'https://snapinsta.app/action2.php';
        $ch = curl_init();
        $postFields = [
            'url' => $url,
            'token' => 'REMOVED_HISTORICAL_SECRET',
        ];
        curl_setopt($ch, CURLOPT_URL, $api_url);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        return curl_exec($ch);
    }

}

$inst = new Instagram();
echo "<pre>".htmlentities($inst->download('https://www.instagram.com/reel/DBO9c04M9Tc/?utm_source=ig_web_button_share_sheet&igsh=ZDNlZDc0MzIxNw=='))."</pre>\n";
<?php


class Instagram {
    const API_KEY = 'REMOVED_HISTORICAL_SECRET';

    public function getLink($url) {
        $headers = [
            "X-RapidAPI-Key: ". self::API_KEY,
            "X-RapidAPI-Host: social-media-video-downloader.p.rapidapi.com"
        ];
        $api_url = 'https://social-media-video-downloader.p.rapidapi.com/smvd/get/all?url=' . $url . '&filename=download';
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $api_url);
        curl_setopt($ch, CURLOPT_POST, 0);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_VERBOSE , true);
        $result = curl_exec($ch);
        curl_close($ch);
        return $result;
    }

    public function download($url) {
        $meta = json_decode($this->getLink($url), true);
        $this->log($meta);
        if(!empty($meta['links'])) {
            foreach($meta['links'] as $link) {
                if($link['quality'] == 'video_hd_original_0') {
                    $videoUrl = $link['link'];
                    break;
                }
                if($link['quality'] == 'video_render_1080p') {
                    $videoUrl = $link['link'];
                    break;
                }
            }
        }
        if(!empty($videoUrl)) {
            $video = file_get_contents($videoUrl);
            $localPath = 'images/' . $meta['r_id']. '.mp4';
            file_put_contents($localPath, $video);
            return $localPath;
        } else {
            echo "<pre>";
            var_dump($meta);
            return false;
        }
    }

    public function log($text) {
        $filename = "logs/instaLog_" . date("Y-m") . ".txt";
        $text = is_array($text) ? print_r($text, true) : $text;
        $log = date("Y-m-d H:i:s") . ';' . $text . "\n";
        file_put_contents($filename, $log, FILE_APPEND);
    }

}
if(!empty($_GET['url'])) {
    $inst = new Instagram();
    $inst->download($_GET['url']);
}
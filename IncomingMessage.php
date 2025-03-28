<?php

namespace kirde\KobametalBot;

// Eingehende Nachricht
class IncomingMessage {
    public $dataString;
    public $data = [];
    public $type = '';
    public $botName = '';
    public $customEmojis = [];

    public function __construct($botName) {
        $this->botName = $botName;
        $this->dataString = file_get_contents("php://input");

        // Text
    // Historical private update omitted.
        //error_log($this->dataString);
        $this->data = json_decode($this->dataString, TRUE);

        if (isset($this->data['message']['text'])) {
            $this->data['message']['text'] = str_ireplace('@'.$this->botName, '', $this->data['message']['text']);
            $this->type = 'TEXT';
        } else if (isset($this->data['message']['location'])) {
            $this->type = 'LOCATION';
        }
        if(!empty($this->data['message']['entities'])) {
            foreach ($this->data['message']['entities'] as $entity) {
                if(!empty($entity['custom_emoji_id'])) {
                    $this->customEmojis[] = $entity['custom_emoji_id'];
                }
            }
        }
    }

}
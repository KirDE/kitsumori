<?php
require_once dirname(__DIR__).'/ChatActions.php';
use kirde\KobametalBot\ChatActions;
$pattern='assistant|помощник(?:а|у|ом)?';
foreach(['Assistant'=>true,'Помощнику'=>true,'(assistant)'=>true,'notassistant'=>false,'assistant_name'=>false,''=>false] as $text=>$expected){
 if(ChatActions::containsAlias($text,$pattern)!==$expected)throw new RuntimeException('alias matching');
}
if(ChatActions::containsAlias('Assistant',null))throw new RuntimeException('disabled aliases');
echo "Configured alias tests passed.\n";

<?php
// Execute the installed handler skip block against spies, not a copied predicate.
$source=file_get_contents(__DIR__.'/../Modules/QuestionModule.php');
$start=strpos($source,'        // Optional mentions and replies used only');
$end=strpos($source,'        if ($this->isAiFailureResponse($response)) {',$start);
$gate=substr($source,$start,$end-$start);
$spy=new class { public $bot; public array $effects=[]; function __construct(){$this->bot=$this;}function log($s){$this->effects[]='skip';}};
$run=Closure::bind(function($gate,$response,$isPassiveDialog,$isChatCommentRequest){$myMessageId=123;eval($gate.'$this->effects[]="published_or_mutated";');},$spy,$spy);
$count=0;
foreach ([true,false] as $passive) foreach ([true,false] as $alias) {
    foreach (['[SKIP]','[skip].',' [SKIP]! ','Substantive answer','Explain [SKIP] in code'] as $i=>$reply) {
        $spy->effects=[];$run($gate,$reply,$passive,$alias);
        if($spy->effects!==[($passive||$alias)&&$i<3?'skip':'published_or_mutated'])throw new RuntimeException('Handler boundary');
        $count++;
    }
}
$gatePos=strpos($source,'// Optional mentions and replies used only');
foreach (["LyricsCommand::deliverSelection",'$this->applyMemoryDecision(',"foreach ($".'legacyDialogUpdates as $update)',"// Insert user query only"] as $effect) {
    $pos=strpos($source,$effect,$gatePos);
    if($pos===false||$pos<$gatePos)throw new RuntimeException('Side effect ordering');
    $count++;
}
echo "PASS: optional reply boundary $count checks\n";

<?php
// JimScan: AllStar net schedule. Times are computed in the browser from data/nets.json (see js/netsched.js).
require_once('include/common.php');
$html = new Html();
$msg = [];
asInit($msg);
$db = dbInit();
$userCnt = checkTables($db, $msg);
if(!$userCnt)
	redirect('user/');
$cfgModel = new CfgModel($db);
$userModel = new UserModel($db);
$user = $userModel->validate();
if(!readOk())
	redirect('user/');
$node = getAmiCfg($msg) ? $amicfg->node : '';

pageInit();
$colorKey = jimColorKey('nets');
$canConnect = modifyOk() ? 'true' : 'false';
$canLog = logbookOk() ? 'true' : 'false';
$tz = htmlspecialchars(jimDisplayTz());
echo <<<HTML
<main class="jim" id="netsPage" data-localnode="$node" data-canconnect="$canConnect" data-canlog="$canLog" data-tz="$tz">
<div class="toolbar">
  <h1 class="grow" style="margin:0">Nets</h1>
  <span class="muted" id="clock"></span>
  <label class="muted"><input type="checkbox" id="onlyFollowed"> mine only</label>
  <label class="muted"><input type="checkbox" id="showUnverified" checked> show unverified</label>
</div>
<h2>On now</h2>
<div id="onNow" class="cards"></div>
<h2>Up next <span class="muted" style="font-weight:400">(next 24 hours)</span></h2>
<div id="upNext" class="cards"></div>
<h2>This week <span class="muted" style="font-weight:400" id="weekLabel"></span></h2>
<div id="week" class="tablewrap"></div>
<p class="muted" id="netsFoot"></p>
{$colorKey}
</main>
<script src="$urlbase/js/netsched.js" defer></script>
<script src="$urlbase/js/nets.js" defer></script>
HTML;
asExit();

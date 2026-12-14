<?php
// JimScan: Pi + AllStarLink status. Data from api/status.php (collector snapshot) and api/favhealth.php.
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
pageInit();
$colorKey = jimColorKey('status');
echo <<<HTML
<main class="jim" id="statusPage">
<div class="toolbar">
  <h1 class="grow" style="margin:0">Status</h1>
  <span class="pill" id="overall">loading&hellip;</span>
  <span class="muted" id="statusAge"></span>
</div>
<div id="statusErr"></div>
<div class="cards" id="statusCards"></div>
<h2>Favorites health</h2>
<div class="toolbar">
  <select id="favsSel"></select>
  <span class="muted" id="favsSummary"></span>
</div>
<div class="tablewrap" id="favsHealth"></div>
{$colorKey}
</main>
<script src="$urlbase/js/status.js" defer></script>
HTML;
asExit();

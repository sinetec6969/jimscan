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
<h2>History</h2>
<div class="toolbar">
  <span class="seg"><button type="button" data-days="7" class="on">7 days</button><button type="button" data-days="30">30 days</button></span>
  <span class="muted grow" id="histNote"></span>
</div>
<div class="cards" id="uptimeTiles"></div>
<div class="card hist">
  <h3>CPU temperature <span class="muted" id="tempNow"></span></h3>
  <div id="chTemp" class="chartbox"></div>
  <h3>Registered with AllStarLink</h3>
  <div id="chReg" class="chartbox"></div>
  <h3>Internet and stats.allstarlink.org reachable</h3>
  <div id="chNet" class="chartbox"></div>
  <div class="stlegend muted"><span><i class="st-good"></i> OK</span><span><i class="st-part"></i> problem for part of the period</span>
    <span><i class="st-bad"></i> problem the whole period</span><span><i class="st-none"></i> no data</span></div>
  <h3>Links on this node</h3>
  <div id="chLinks" class="chartbox"></div>
  <details><summary>Table (per day)</summary><div class="tablewrap" id="histTable"></div></details>
</div>
<h2>Favorites health</h2>
<div class="toolbar">
  <select id="favsSel"></select>
  <span class="muted" id="favsSummary"></span>
</div>
<div class="tablewrap" id="favsHealth"></div>
{$colorKey}
</main>
<script src="$urlbase/js/charts.js" defer></script>
<script src="$urlbase/js/status.js" defer></script>
HTML;
asExit();

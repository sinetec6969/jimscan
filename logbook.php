<?php
// JimScan: contact logbook with QRZ/HamDB lookup and ADIF/CSV import/export.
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
if(!logbookOk())
	redirect('user/');
pageInit();
echo <<<HTML
<main class="jim" id="logPage">
<div class="toolbar">
  <h1 class="grow" style="margin:0">Logbook</h1>
  <a class="btn" href="$urlbase/api/log.php?a=export&amp;fmt=adif">Export ADIF</a>
  <a class="btn" href="$urlbase/api/log.php?a=export&amp;fmt=csv">Export CSV</a>
  <a class="btn" href="$urlbase/api/log.php?a=export&amp;fmt=lotw" title="Direct RF contacts only, ready to sign with TQSL">Export for LoTW</a>
  <button type="button" id="statsBtn">Stats</button>
  <label class="btn">Import&hellip;<input type="file" id="importFile" accept=".adi,.adif,.csv,.txt" hidden></label>
  <button type="button" id="settingsBtn">Settings</button>
</div>

<form id="qsoForm" class="card" autocomplete="off">
  <input type="hidden" name="qso_id">
  <input type="hidden" name="net_id">
  <div class="row">
    <h3 class="grow" id="formTitle">New contact</h3>
    <span id="lookupStatus" class="muted"></span>
  </div>
  <div class="qso-grid">
    <label>Call<input type="text" name="call" required maxlength="15" autocapitalize="characters" spellcheck="false" style="text-transform:uppercase;font-weight:600"></label>
    <label>Date (UTC)<input type="date" name="qso_date" required></label>
    <label>Time (UTC)<input type="time" name="time_on" required></label>
    <label>Via<select name="via"></select></label>
    <label>AllStar node<input type="text" name="asl_node" inputmode="numeric" maxlength="7"></label>
    <label>Freq (MHz)<input type="text" name="freq" inputmode="decimal" maxlength="12"></label>
    <label>Band<input type="text" name="band" maxlength="8" placeholder="auto"></label>
    <label>Mode<input type="text" name="mode" maxlength="12"></label>
    <label>RST sent<input type="text" name="rst_sent" maxlength="6"></label>
    <label>RST rcvd<input type="text" name="rst_rcvd" maxlength="6"></label>
    <label>Name<input type="text" name="name" maxlength="80"></label>
    <label>QTH<input type="text" name="qth" maxlength="80"></label>
    <label>State<input type="text" name="state" maxlength="40"></label>
    <label>Country<input type="text" name="country" maxlength="60"></label>
    <label>Grid<input type="text" name="gridsquare" maxlength="8"></label>
    <label class="wide">Comment<input type="text" name="comment" maxlength="500"></label>
  </div>
  <div id="callHint"></div>
  <div id="dupeWarn"></div>
  <div class="row" style="margin-top:8px">
    <button type="submit" class="primary">Save</button>
    <button type="button" id="nowBtn">Now</button>
    <button type="button" id="clearBtn">Clear</button>
    <span class="grow"></span>
    <span class="muted" id="lookupMeta"></span>
  </div>
</form>

<section id="statsCard" class="card" hidden></section>

<div class="toolbar" id="qrzBar" hidden>
  <span class="grow" id="qrzSummary"></span>
  <button type="button" id="qrzUpload" class="primary">Upload to QRZ Logbook</button>
  <button type="button" id="qrzRetry">Retry failed</button>
</div>

<div class="toolbar">
  <input type="search" id="q" placeholder="Search call, name, QTH, node, comment" class="grow">
  <select id="viaFilter"><option value="">All</option></select>
  <span class="muted" id="logCount"></span>
</div>
<div class="tablewrap" id="logTable"></div>
<div class="row" style="justify-content:center;margin:10px"><button type="button" id="moreBtn" hidden>Load more</button></div>

<dialog id="settingsDlg" class="card">
  <form method="dialog" id="settingsForm">
    <h3>Logbook settings</h3>
    <div class="qso-grid">
      <label>Station callsign<input type="text" name="station_callsign" maxlength="15" style="text-transform:uppercase"></label>
      <label>My grid<input type="text" name="my_gridsquare" maxlength="8"></label>
      <label>Default via<select name="default_via"></select></label>
      <label>Default mode<input type="text" name="default_mode" maxlength="12"></label>
      <label>Default band<input type="text" name="default_band" maxlength="8" placeholder="none" title="Pre-filled on new contacts, e.g. your node radio's band (70cm). QRZ Logbook needs a band."></label>
      <label>QRZ username<input type="text" name="qrz_user" maxlength="40" autocomplete="off"></label>
      <label>QRZ password<input type="password" name="qrz_pass" maxlength="80" autocomplete="new-password" placeholder="unchanged"></label>
    </div>
    <p class="muted" id="qrzState"></p>
    <h4>QRZ Logbook upload</h4>
    <div class="qso-grid">
      <label class="wide">QRZ Logbook API key<input type="password" name="qrz_logbook_key" maxlength="40" autocomplete="off" placeholder="unchanged"></label>
    </div>
    <p class="muted" id="qrzLbState"></p>
    <p class="muted">Find the key on QRZ.com under <b>My Logbook → Settings → API</b> (QRZ includes it with some subscriptions).
    It's stored in /etc/jimscan/secrets.ini on the Pi and never sent back to the browser. The logbook's callsign must match the
    station callsign above.</p>
    <div class="row"><button type="button" id="qrzTest">Test the key</button> <button type="button" id="clearQrzLb">Remove key</button></div>
    <p class="muted">QRZ needs an XML data subscription for full records; without one JimScan uses HamDB. The password is stored in /etc/jimscan/secrets.ini on the Pi and is never sent back to the browser.</p>
    <div class="row">
      <button type="button" class="primary" id="saveSettings">Save</button>
      <button type="button" id="clearQrz">Remove QRZ login</button>
      <span class="grow"></span>
      <button value="cancel">Close</button>
    </div>
  </form>
</dialog>
</main>
<script src="$urlbase/js/logbook.js" defer></script>
HTML;
asExit();

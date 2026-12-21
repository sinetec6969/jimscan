<?php
// JimScan: Station page (Admin). Settings that used to mean editing files: display time zone, radio interface
// USB IDs, services on the Status page, and the home LAN ranges allowed to reach JimScan.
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
if(!adminUser())
	redirect('user/');
pageInit();
echo <<<HTML
<main class="jim" id="stationPage">
<div class="toolbar">
  <h1 class="grow" style="margin:0">Station setup</h1>
  <span class="muted" id="savedNote"></span>
  <button type="button" class="primary" id="saveBtn" disabled>Save</button>
</div>
<p class="muted">These replace editing JimScan's files by hand. Saved to <code>/etc/jimscan/settings.json</code>
(the previous version is kept as <code>settings.json.bak</code>).</p>
<div id="stErr"></div>

<section class="card st">
  <h3>Time zone</h3>
  <p class="muted">The Nets page shows net times in this zone. Nets keep their own published zones; only the display changes.</p>
  <div class="row"><input type="text" id="tz" list="tzList" size="28" spellcheck="false" placeholder="e.g. America/Chicago">
    <datalist id="tzList"></datalist> <span class="muted" id="tzNow"></span></div>
</section>

<section class="card st">
  <h3>Radio interface</h3>
  <p class="muted">The Status page checks that these USB chips are attached. Most interfaces have a USB sound chip
  (C-Media CM108/CM119) and some also a USB serial chip.</p>
  <div class="tablewrap" id="usbCfg"></div>
  <h4>USB devices attached now</h4>
  <div class="tablewrap" id="usbNow"></div>
  <div class="row" style="margin-top:6px"><input type="text" id="usbId" size="10" placeholder="vvvv:pppp" spellcheck="false">
    <input type="text" id="usbName" size="24" placeholder="Name, e.g. URI audio"> <button type="button" id="usbAdd">Add by ID</button></div>
</section>

<section class="card st">
  <h3>Services on the Status page</h3>
  <p class="muted">systemd units to check, one per line (e.g. <code>asterisk</code>, <code>allmon3</code>, <code>asl3-update-astdb.timer</code>).</p>
  <textarea id="services" rows="6" cols="34" spellcheck="false"></textarea>
  <div><button type="button" id="svcDefaults">Reset to defaults</button></div>
</section>

<section class="card st">
  <h3>Home network access</h3>
  <p class="muted">JimScan answers only on these home LAN ranges, your tailnet and the Pi itself, never the open
  internet. Only private ranges are accepted (10.x, 172.16&ndash;31.x, 192.168.x, IPv6 fd00::/8). One per line.</p>
  <textarea id="lan" rows="3" cols="34" spellcheck="false"></textarea>
  <div class="muted" id="lanDetected"></div>
  <div id="lanApplied"></div>
</section>

<section class="card st" id="dmrCard">
  <h3>DMR hotspot</h3>
  <p class="muted">Show a Pi-Star DMR hotspot on the Scan and Status pages: whether it's connected to BrandMeister, its
  talkgroups and who was heard. JimScan only reads the hotspot's dashboard and BrandMeister's public information; nothing on
  the hotspot changes.</p>
  <label class="row"><input type="checkbox" id="dmrEnabled"> <b>Show the DMR hotspot</b></label>
  <div class="row"><label>Pi-Star address <input type="text" id="dmrHost" size="30" spellcheck="false" autocapitalize="off"
    placeholder="e.g. pi-star.local"></label> <button type="button" id="dmrTest">Test</button></div>
  <div class="muted" id="dmrDetected"></div>
  <div class="row"><label>BrandMeister hotspot ID <input type="text" id="dmrId" size="12" inputmode="numeric" spellcheck="false"
    placeholder="e.g. 312345601"></label> <span class="muted">Test fills this in from the Pi-Star.</span></div>
  <p class="muted">The address must be on your home network or tailnet: a name like <code>pi-star</code>, <code>pi-star.local</code>
  or <code>pi-star.your-tailnet.ts.net</code>, or a private or Tailscale IP address.</p>
  <div id="dmrProbe"></div>
</section>

<section class="card st" id="alertsCard">
  <h3>Alerts</h3>
  <p class="muted">Push notifications to your phone through <a href="https://ntfy.sh" target="_blank" rel="noopener">ntfy</a>
  (free, no account needed). Install the ntfy app, subscribe to a topic name that's hard to guess, and enter the same name here.
  Anyone who knows the topic can read the alerts, so don't use your call sign. A self-hosted ntfy server works too.</p>
  <label class="row"><input type="checkbox" id="alEnabled"> <b>Send alerts</b></label>
  <div class="row"><label>Server <input type="text" id="alUrl" size="26" spellcheck="false" placeholder="https://ntfy.sh"></label>
    <label>Topic <input type="text" id="alTopic" size="24" spellcheck="false" placeholder="e.g. pi-node-7f3k9q2x"></label>
    <button type="button" id="alGen" title="Make up a random topic name">Random</button></div>
  <div class="row"><label>Access token <input type="password" id="alToken" size="26" autocomplete="off"
    placeholder="only for a protected topic"></label> <span class="muted" id="alTokenNote"></span></div>
  <h4>Tell me when</h4>
  <div class="altrig">
    <label><input type="checkbox" data-trig="registration"> the node is unregistered or Asterisk stops answering</label>
    <label><input type="checkbox" data-trig="network"> the internet or AllStarLink can't be reached (for 10 min)</label>
    <label><input type="checkbox" data-trig="temperature"> the CPU is at or above <input type="number" id="alTemp" min="50" max="95" style="width:4.5em"> °C</label>
    <label><input type="checkbox" data-trig="power"> undervoltage, or the radio interface is unplugged</label>
    <label><input type="checkbox" data-trig="services"> a service on the Status page isn't running</label>
    <label><input type="checkbox" data-trig="astdb"> the node database is more than 2 days old</label>
    <label><input type="checkbox" data-trig="nets"> a net I follow starts in <input type="number" id="alNetMin" min="1" max="120" style="width:4.5em"> minutes
      <span class="muted" id="alFollowed"></span></label>
  </div>
  <p class="muted">A problem must last a minute or two before it alerts. You get one message when it starts and one when it clears,
  a reminder every 6 hours while it lasts, and never more than 10 an hour.</p>
  <div class="row"><button type="button" id="alTest">Send a test alert</button> <span id="alStatus"></span></div>
</section>
</main>
<script src="$urlbase/js/station.js" defer></script>
HTML;
asExit();

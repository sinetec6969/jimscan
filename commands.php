<?php
// JimScan: run Asterisk CLI commands from Allmon3-style templates ([syscmds] in commands.ini / Allmon3 web.ini).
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
if(!jimCmdOk())
	redirect('user/');
pageInit();
$target = htmlspecialchars(preg_replace('/\D/', '', $_GET['target'] ?? ''));
echo <<<HTML
<main class="jim" id="cmdPage" data-target="$target">
<div class="toolbar">
  <h1 class="grow" style="margin:0">Commands <span class="muted" style="font-weight:400" id="cmdNode"></span></h1>
  <button type="button" id="editBtn" hidden>Edit templates</button>
</div>

<form id="cmdForm" class="card" autocomplete="off">
  <div class="cmdgrid">
    <label for="cmdTpl">Command template</label>
    <select id="cmdTpl"><option value="">Loading&hellip;</option></select>
    <label for="cmdTarget">Target node <span class="muted">(fills %)</span></label>
    <span><input type="text" id="cmdTarget" inputmode="numeric" list="connList" placeholder="node #" size="10" value="$target">
      <datalist id="connList"></datalist> <span class="muted" id="connHint"></span></span>
    <label for="cmdText">Command</label>
    <input type="text" id="cmdText" spellcheck="false" placeholder="pick a template or type an Asterisk CLI command">
    <span></span>
    <span><button type="submit" class="primary" id="runBtn">Execute</button>
      <span class="muted" id="cmdHint"></span></span>
  </div>
</form>

<h2>Output</h2>
<div id="cmdOut"><p class="muted">Nothing run yet.</p></div>

<details class="card" id="cmdLogBox"><summary><b>Recent commands</b> <span class="muted">(all users)</span></summary>
  <div class="tablewrap" id="cmdLog"></div></details>
<p class="muted" id="cmdSrc"></p>

<dialog id="editDlg" class="card">
  <h3>Command templates</h3>
  <p class="muted">Same format as Allmon3's <code>[syscmds]</code>: <code>command text = Label</code>. <code>@</code> is your node,
  <code>%</code> the target node. A <code>[syscmds-NODE]</code> section is shown only for that node. Saved to
  <code>/etc/jimscan/commands.ini</code> (the previous version is kept as <code>commands.ini.bak</code>).</p>
  <textarea id="editText" rows="20" spellcheck="false" style="width:100%;font-family:ui-monospace,monospace;font-size:12px"></textarea>
  <div class="row"><span class="grow error" id="editErr"></span>
    <button type="button" id="editCancel">Cancel</button> <button type="button" class="primary" id="editSave">Save</button></div>
</dialog>
</main>
<script src="$urlbase/js/commands.js" defer></script>
HTML;
asExit();

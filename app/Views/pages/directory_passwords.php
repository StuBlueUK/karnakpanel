<h2>🔒 Directory passwords <small style="color:var(--muted)">HTTP Basic Auth for a folder — the browser asks for a login before anything is served</small></h2>
<?php $tab = 'dirpasswords'; require __DIR__.'/_domaintabs.php'; ?>
<div class="card"><h3>Protect a folder</h3>
<form class="inline" method="post" action="/directory-passwords/create">
<input type="hidden" name="csrf" value="<?=Helpers::csrf()?>">
<label style="display:flex;flex-direction:column;gap:2px;font-size:12px;color:var(--muted)">Domain<select name="domain_id" required><option value="">— choose a domain with SSL —</option><?php foreach(($domains ?? []) as $d):?><option value="<?=$d['id']?>"<?=empty($d['ssl_enabled'])?' disabled':''?>><?=Helpers::e($d['domain'])?><?=empty($d['ssl_enabled'])?' — issue SSL first':''?></option><?php endforeach;?></select></label>
<label style="display:flex;flex-direction:column;gap:2px;font-size:12px;color:var(--muted)">Folder<input name="path" type="text" value="" placeholder="/members" style="min-width:150px" required></label>
<label style="display:flex;flex-direction:column;gap:2px;font-size:12px;color:var(--muted)">Login<input name="username" type="text" placeholder="visitor" autocomplete="off" style="min-width:110px" required></label>
<label style="display:flex;flex-direction:column;gap:2px;font-size:12px;color:var(--muted)">Password<input name="password" type="password" placeholder="8+ characters" autocomplete="new-password" style="min-width:130px" required></label>
<label style="display:flex;flex-direction:column;gap:2px;font-size:12px;color:var(--muted)">Label<input name="label" type="text" value="Protected area" maxlength="60" style="min-width:140px"></label>
<button class="btn small">Add protection</button></form>
<small style="color:var(--muted)">The folder must already exist inside the site (e.g. <code>/members</code>). Use <code>/</code> to lock the whole site; Let's Encrypt renewal stays reachable. Several logins can share one folder. <b>HTTPS is required</b> — Basic Auth sends the password with every request, so domains without a certificate are disabled here (issue SSL from the Domains page first).</small></div>

<?php foreach(($dirs ?? []) as $dir): $logins = ($users ?? [])[(int)$dir['id']] ?? []; ?>
<div class="card"><h3><?=Helpers::e($dir['domain'])?><code><?=Helpers::e($dir['path'] === '/' ? ' (whole site)' : $dir['path'])?></code>
<small style="color:var(--muted)"><?=Helpers::e($dir['label'])?></small>
<?php if(empty($dir['ssl_enabled'])):?><span class="pill err" title="Basic Auth sends the password on every request; over plain HTTP it is readable on the network. Issue SSL and make sure HTTP redirects to HTTPS. Existing logins can still be managed, but do not rely on this until HTTPS is live.">⚠ no SSL — passwords could leak</span><?php endif;?></h3>
<table><tr><th>Login</th><th></th></tr>
<?php foreach($logins as $l):?><tr><td><code><?=Helpers::e($l['username'])?></code></td><td>
<form method="post" action="/directory-passwords/user/delete" onsubmit="return confirm('Remove login <?=Helpers::e($l['username'])?>?<?=count($logins) === 1 ? ' This is the LAST login — the folder becomes public.' : ''?>')" style="display:inline"><input type="hidden" name="csrf" value="<?=Helpers::csrf()?>"><input type="hidden" name="id" value="<?=$l['id']?>"><button class="btn small danger">Remove</button></form></td></tr><?php endforeach;?>
<?php if(empty($logins)):?><tr><td colspan="2" style="color:var(--muted)">No logins — nobody can open this folder yet. Add one below.</td></tr><?php endif;?>
</table>
<form class="inline" method="post" action="/directory-passwords/user" style="margin-top:8px">
<input type="hidden" name="csrf" value="<?=Helpers::csrf()?>">
<input type="hidden" name="auth_id" value="<?=$dir['id']?>">
<input name="username" type="text" placeholder="login" autocomplete="off" required>
<input name="password" type="password" placeholder="new password 8+" autocomplete="new-password" required>
<button class="btn small">Add / reset login</button>
<small style="color:var(--muted)">Adding an existing login resets its password.</small></form>
<form method="post" action="/directory-passwords/delete" onsubmit="return confirm('Remove password protection from <?=Helpers::e($dir['domain'].$dir['path'])?>? All its logins are deleted and the folder becomes public.')" style="margin-top:8px"><input type="hidden" name="csrf" value="<?=Helpers::csrf()?>"><input type="hidden" name="auth_id" value="<?=$dir['id']?>"><button class="btn small danger">Remove protection</button></form>
</div>
<?php endforeach;?>
<?php if(empty($dirs)):?><div class="card" style="color:var(--muted)">No protected folders yet.</div><?php endif;?>

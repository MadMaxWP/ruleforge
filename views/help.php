<?php // only in english ?>
<div lang="en" dir="ltr">
<h1>Help</h1>
<hr>
<ul>
    <li><a href="#start">Where to start</a></li>
    <li><a href="#how">How a filter works</a></li>
    <li><a href="#checks">Writing a check</a></li>
    <li><a href="#more">Shorter ways to write</a></li>
    <li><a href="#patterns">Patterns</a></li>
    <li><a href="#tips">Errors, warnings and tips</a></li>
    <li><a href="#conditions">Conditions</a></li>
    <li><a href="#debug">Finding out why</a></li>
    <li><a href="#save">Putting a filter on a wiki</a></li>
    <li><a href="#global">Global filters</a></li>
    <li><a href="#limits">What this tool can't do</a></li>
</ul>

<h2 id="start">Where to start</h2>
<div class="table-responsive">
<table class="table table-bordered">
    <thead><tr><th>You want to</th><th>Go to</th></tr></thead>
    <tbody>
        <tr><td>Make a filter without writing code</td><td><a href="examples.php">Examples</a>, then "Open in Make". Or start empty in <a href="make.php">Make</a>.</td></tr>
        <tr><td>Know what a filter does</td><td><a href="check.php">Check</a>, under "In plain words"</td></tr>
        <tr><td>See the tips on the wiki itself</td><td>The <a href="https://github.com/MadMaxWP/ruleforge#script">script</a>, it shows them on Special:AbuseFilter</td></tr>
        <tr><td>Find out why a filter doesn't work</td><td><a href="check.php">Check</a> for mistakes, then <a href="test.php">Test</a> with an edit it should catch</td></tr>
        <tr><td>Find old or broken filters on a wiki</td><td><a href="scan.php">Scan</a></td></tr>
        <tr><td>Match many spellings of a word</td><td><a href="regex.php">Patterns</a></td></tr>
        <tr><td>Copy a filter to another wiki</td><td><a href="compare.php">Compare</a></td></tr>
        <tr><td>Look up a variable or function</td><td><a href="reference.php">Variables</a></td></tr>
    </tbody>
</table>
</div>

<h2 id="how">How a filter works</h2>
<p>A wiki runs its filters before an edit, move, upload or new account is saved. If the rules are true, the filter matches, and its actions happen: only log it, tag, warn, disallow and so on.</p>
<p>Rules are checks joined with these signs:</p>
<div class="table-responsive">
<table class="table table-bordered">
    <thead><tr><th>Sign</th><th>Meaning</th></tr></thead>
    <tbody>
        <tr><td><code>&amp;</code></td><td>and, both must be true</td></tr>
        <tr><td><code>|</code></td><td>or, one is enough</td></tr>
        <tr><td><code>!</code></td><td>not</td></tr>
        <tr><td><code>( )</code></td><td>keeps checks together. Use them when <code>&amp;</code> and <code>|</code> are mixed.</td></tr>
    </tbody>
</table>
</div>
<p>This one matches when a new user adds "buy now" to an article:</p>
<pre>action == "edit" &amp;
page_namespace == 0 &amp;
!("autoconfirmed" in user_groups) &amp;
"buy now" in lcase(added_lines)</pre>

<h2 id="checks">Writing a check</h2>
<div class="table-responsive">
<table class="table table-bordered">
    <thead><tr><th>Good to know</th><th>Write</th></tr></thead>
    <tbody>
        <tr><td>Capitals matter. Make the text small first.</td><td><code>"spam" in lcase(added_lines)</code></td></tr>
        <tr><td>Several words need <code>contains_any</code>, with no list brackets.</td><td><code>contains_any(lcase(added_lines), "spam", "scam")</code></td></tr>
        <tr><td><code>user_age</code> and <code>page_age</code> are in seconds. One day is 86400.</td><td><code>user_age &lt; 7 * 86400</code></td></tr>
        <tr><td><code>edit_delta</code> is in bytes, and below zero when text is removed.</td><td><code>action == "edit" &amp; edit_delta &lt; -5000</code></td></tr>
        <tr><td><code>added_lines</code> has the whole line that changed, also the old words in it. To be sure a word is new, check the removed lines too.</td><td><code>"spam" in added_lines &amp; !("spam" in removed_lines)</code></td></tr>
        <tr><td>Without <code>action</code> the filter also runs on moves, uploads and new accounts.</td><td><code>action == "edit"</code></td></tr>
        <tr><td>Notes go between these signs.</td><td><code>/* why this is here */</code></td></tr>
    </tbody>
</table>
</div>

<h2 id="more">Shorter ways to write</h2>
<p>A wiki doesn't know these, but <a href="check.php">Check</a> can rewrite them. Paste the rules and press "Fix".</p>
<div class="table-responsive">
<table class="table table-bordered">
    <thead><tr><th>You write</th><th>The wiki gets</th></tr></thead>
    <tbody>
        <tr><td><code>summary !rlike "spam"</code></td><td><code>!(summary rlike "spam")</code></td></tr>
        <tr><td><code>return false if "sysop" in user_groups; summary contains "spam"</code></td><td><code>!("sysop" in user_groups) &amp; (summary contains "spam")</code></td></tr>
        <tr><td><code>function low(a) := lcase(rmwhitespace(a)); low(summary) contains "spam"</code></td><td><code>lcase(rmwhitespace(summary)) contains "spam"</code></td></tr>
        <tr><td><code>n := 0; for w in ["a", "b"] do n += count(w, summary); end; n &gt; 3</code></td><td><code>n := 0; n := n + count("a", summary); n := n + count("b", summary); n &gt; 3</code></td></tr>
        <tr><td><code>if user_age &gt; 9 then 1 elseif user_age &gt; 5 then 2 else 3 end</code></td><td><code>if user_age &gt; 9 then 1 else if user_age &gt; 5 then 2 else 3 end end</code></td></tr>
        <tr><td><code>n := 1; if user_mobile then n := 2; n++; end; n &gt; 1</code></td><td><code>n := 1; if user_mobile then (n := 2; n := n + 1) end; n &gt; 1</code></td></tr>
        <tr><td><code>bit_and(user_age, 1) == 1</code></td><td><code>(user_age % 2) == 1</code></td></tr>
    </tbody>
</table>
</div>
<ul>
    <li><code>!</code> works before every word like <code>in</code> or <code>contains</code>.</li>
    <li><code>return</code> can have any value, and <code>unless</code> instead of <code>if</code>. It only works between the lines of a filter, not in brackets.</li>
    <li>A function has one line and can't call itself.</li>
    <li>A list for <code>for</code> has to be written in the rules, like <code>["a", "b"]</code> or <code>1..5</code>. Every round is written out, so long lists use many conditions.</li>
    <li>There are also <code>bit_or</code>, <code>bit_xor</code>, <code>shift_left</code> and <code>shift_right</code>. The second value is a plain number. The first one loses what is after the point.</li>
</ul>
<p>The wiki only keeps the rewritten rules, so save your own version somewhere.</p>

<h2 id="patterns">Patterns</h2>
<p>A pattern (regex) finds text that can be written in many ways. Use <code>rlike</code>, or <code>irlike</code> when capitals don't matter.</p>
<div class="table-responsive">
<table class="table table-bordered">
    <thead><tr><th>Pattern</th><th>Finds</th></tr></thead>
    <tbody>
        <tr><td><code>colou?r</code></td><td>color, colour</td></tr>
        <tr><td><code>cat|dog</code></td><td>cat or dog</td></tr>
        <tr><td><code>lo+l</code></td><td>lol, loool</td></tr>
        <tr><td><code>\d{10}</code></td><td>10 digits in a row</td></tr>
        <tr><td><code>\bcat\b</code></td><td>cat, but not category</td></tr>
        <tr><td><code>example\.com</code></td><td>example.com. A dot without <code>\</code> is any character.</td></tr>
    </tbody>
</table>
</div>
<p><code>\b</code> does not work well with Hindi and other scripts that have vowel signs. "Whole words only" in <a href="make.php">Make</a> does.</p>

<h2 id="tips">Errors, warnings and tips</h2>
<div class="table-responsive">
<table class="table table-bordered">
    <thead><tr><th><a href="check.php">Check</a> says</th><th>Meaning</th></tr></thead>
    <tbody>
        <tr><td><span class="label label-danger">Error</span></td><td>The wiki will not save or run this.</td></tr>
        <tr><td><span class="label label-warning">Warning</span></td><td>It can be saved, but most likely it doesn't do what it looks like.</td></tr>
        <tr><td><span class="label label-info">Tip</span></td><td>It works, but could be clearer, lighter or find more.</td></tr>
    </tbody>
</table>
</div>
<p>The tool can't know what a filter is meant to catch, so you decide which tips fit. Test the filter before you change it on a wiki.</p>

<h2 id="conditions">Conditions</h2>
<p>All filters of a wiki share one limit of conditions for each edit. Nearly every comparison and function uses one. Over the limit, the edit gets a tag and filters that are left may not run.</p>
<p>A filter stops at the first check joined with <code>&amp;</code> that is false. So put light checks that are rarely true first, like <code>action</code>, namespace and user groups, and patterns last. "Lighter version" in <a href="check.php">Check</a> does this for you and keeps what the filter matches.</p>

<h2 id="debug">Finding out why</h2>
<p><a href="test.php">Test</a> shows what each check said, the values it looked at and the text it found. Checks after the first false one are not needed on a wiki. They are worked out here anyway, so you see everything that has to change.</p>
<p>"Try on real edits" in <a href="check.php">Check</a> runs a filter with and without a fix on real edits of a wiki and lists the ones where the answer is different.</p>
<div class="table-responsive">
<table class="table table-bordered">
    <thead><tr><th>You have</th><th>Test on</th></tr></thead>
    <tbody>
        <tr><td>A text you made up</td><td>My own text. "More details" has the user, page and action.</td></tr>
        <tr><td>An edit that was saved</td><td>One edit</td></tr>
        <tr><td>An edit that was stopped, a move or a new account</td><td>Abuse log entry. Some wikis show the details only to users with more rights. Then paste the entry as JSON.</td></tr>
        <tr><td>A vandal or a page to watch</td><td>Latest edits, with only that user, page or tag</td></tr>
        <tr><td>A filter you changed</td><td>What it matched before. It lists what is no longer matched. On wikis with a closed log only saved edits are there.</td></tr>
    </tbody>
</table>
</div>
<p>"Also work out" shows the value of anything you type, like <code>length(added_lines)</code> or a part of the rules.</p>
<p>"History" next to a loaded filter lists its older versions and what changed in each.</p>

<h2 id="save">Putting a filter on a wiki</h2>
<ol>
    <li>Test it here with an edit it should catch and one it should not.</li>
    <li>On the wiki open Special:AbuseFilter/import and paste the import text from Make, or open Special:AbuseFilter/new and paste the rules.</li>
    <li>Turn it on without any action first, so it only logs.</li>
    <li>Look at the log for a few days. Fix the wrong matches.</li>
    <li>Then add tag, warn or disallow.</li>
</ol>
<p>You need the right to edit filters on that wiki.</p>

<h2 id="global">Global filters</h2>
<p>These are kept on Meta and run on other public wikis too. English and Japanese Wikipedia don't use them.</p>
<ul>
    <li>Write <code>global-88</code> as the filter number to load one, on any wiki.</li>
    <li>Write <code>global</code> as the wiki in <a href="scan.php">Scan</a> to check all public ones.</li>
    <li>Write <code>global</code> as the other wiki in <a href="compare.php">Compare</a> to see what to change before a local filter is made global.</li>
    <li>Tick "Global filter" in <a href="make.php">Make</a> to get it in the import text. Other wikis ignore that.</li>
</ul>
<p>Groups, namespace numbers and page titles differ between wikis, so be careful with them. On other wikis a global filter can't block. Its warn and disallow can only use the default messages.</p>

<h2 id="limits">What this tool can't do</h2>
<ul>
    <li>Load private filters. Most global filters are private. If you can see the rules, paste them.</li>
    <li>Save to a wiki. Copy the rules or the import text.</li>
    <li>Know everything a wiki knows. Except for log entries, Test works out links, signatures and diffs itself, so they can differ a little. It says when something is missing.</li>
</ul>
<p>What you paste is not saved or written to the tool's logs.</p>
<p>The full list of what filters can do is on <a href="https://www.mediawiki.org/wiki/Extension:AbuseFilter/Rules_format">mediawiki.org</a>.</p>
</div>

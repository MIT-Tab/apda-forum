# APDA Point Calculator

The plugin serves `/point-calculator/` on sites with APDA's unified header. It
links there from the homepage resources and from the existing Point Calculator
menu entry in the header and drawer. The saved menu and posts are unchanged.

A link such as `/point-calculator/?teams=63&schools=4` restores the field and
four-school exception. The old `teamCount` parameter also works. WordPress
renders the point tables from [§5.12](https://apda.online/about/by-laws/).
JavaScript also projects five preliminary rounds. This tool estimates standard
varsity awards and never reads or changes standings.

## Existing bookmarks

If WordPress receives `/calc`, `/calc/` or `/calc/index.php`, it can serve the
calculator directly. On the league site a physical directory may handle those
requests first. A plugin release alone leaves that directory in place.

After verifying the new page, an operator can include
[the optional Apache rule](../scripts/deploy/apda-calc.conf) in the league
site's virtual host or above the generated WordPress block in the document
root's `.htaccess`. It is **not** installed by the plugin or deployment worker.
The temporary redirect preserves queries and only matches the three GET and
HEAD paths above. The old POST handler and other files under `/calc/` are
untouched.

Check the Apache configuration before reloading it. Verify that
`/calc/?teamCount=17` lands on the new page with 17 teams selected, that
`/calc/calc.php` stays on its original path and that the site's other pages
still load. Remove the optional rule before rolling back the plugin. The
previous menu targets then work without any database changes.

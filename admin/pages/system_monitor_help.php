<?php
/**
 * SYSTEM MONITOR — the "How this page works" guide and the one-line (i) help for each section.
 * Included by admin/pages/system_monitor.php. Kept in its own file so the page stays readable.
 *
 * Written for the admin who runs the site, not for a sysadmin: every card says what a number
 * means, what normal looks like here, and what to do when it is not. If a section of the page
 * changes, change its card here.
 */

// One-line help for each section header and tile, keyed by a short name the page uses.
$sysmon_help = [
    'recs'      => 'What to act on, most serious first. “Nothing to act on” is the normal state. Each item says what it rests on, so you can check it.',
    'charts'    => 'How things moved over the chosen window. Look for long stretches high up, not short spikes. Hover or use the arrow keys for exact values.',
    'traffic'   => 'Every request the web server answered, including images and scripts — what kind of program sent it, and what it asked for. Each row is explained under “Traffic” in How this page works.',
    'addresses' => 'The addresses that sent the most requests, labeled This server, Private network, Internal or Internet. Only Internet addresses are outside your network. A single Internet address far above the rest is usually a crawler.',
    'usage'     => 'Which organisms, assemblies and gene sets people open, search, BLAST and download — your own people and the public counted separately.',
    'pages'     => 'What each page costs the server. Sort by any column. Big “Total time” = where the server spends its effort; big “Slowest 5%” = what feels slow to people.',
    'warmcold'  => 'Whether pages found their data already in RAM (warm, fast) or had to read it from disk (cold, slower). Many cold requests = the databases do not fit in RAM.',
    'visitors'  => 'How many PEOPLE used the site and where they were: outside visitors who passed the human check, signed-in users and the institute network. Scrapers that never pass the check are left out. Location comes from a local copy of the free DB-IP database (no address is sent anywhere): the country is reliable, the state or region is usually right for university and home connections and often wrong for phones and VPNs.',
    'gate'      => 'How many requests MOOP let in and how many it turned away. Turned away: sent to the “are you human” check (or refused, for scripts), never solved the check, or refused by the web server\'s rate limits. Let in: people, verified search engines, and the agent API. Below: who the people were.',
    'find'      => 'Three signs of what people want and do not get: searches that found nothing (the words are kept for these only), the other sites that link here, and addresses outside visitors asked for that do not exist (old links to redirect).',
    'visits'    => 'How people move through the site: which pages they open, in what order, and how long they stay on each. Time on a page is measured until the next page opens, so the last page of a visit has no time. Search words are never recorded.',
    'agents'    => 'AI assistants (ChatGPT, Claude, Perplexity …) and scripts using the agent API that llms.txt advertises. Shows which endpoints they call, how fast those answer, errors, and bursts -- a sign an assistant is looping and a bulk endpoint or a lower limit would help. What their users asked is never visible or recorded. Addresses are counted per day: over several days “≤” marks an upper bound, as one address used on two days counts twice.',
    'unused'    => 'Which organisms and gene sets people used in the last 30 days, least used first. Counts are visitor-days: one person on three days counts three. A gene set nobody uses may be hard to find, out of date, or no longer needed.',
    'who'       => 'Who used the server most: logged-in people by name, everyone else by address. Every signed-in user and institute address is listed; of outside addresses, the 200 heaviest each day, and the rest add up in the last row (a scraper spread over thousands of addresses would otherwise make this page too big to load). Kept 30 days, admins only.',
    'slowest'   => 'The slowest single requests. A page that took over 2 seconds (or failed) also gets an “open” link that reloads it with the same settings, so you can see the slowness yourself. Faster requests have no link — their settings are not kept.',
    'capacity'  => 'The figures behind “do we need more RAM, CPUs or PHP workers?”, and how to change the number of PHP workers safely.',
    'heavy'     => 'Pages that are expensive to run (exports, downloads, BLAST). Each address may run these only 20 times a minute, so one visitor cannot swamp the server.',
    'sync'      => 'Whether nginx (the web server) is using the IP ranges and heavy group set in MOOP. It should say “In step with MOOP”.',
    // tiles
    'CPU'                    => 'How busy the processors were over the last minute. Below 60% is relaxed; brief jumps are normal. Long stretches above 80% mean more CPUs would help.',
    'Memory used'            => 'RAM held by programs. Linux also fills spare RAM with cached files — that is not counted here, and is good. Above 90%, the server is short of RAM.',
    'PHP workers busy'       => 'How many of the PHP workers (each builds one page at a time) are busy now. If all are busy, visitors wait in a queue.',
    'Databases that fit in RAM' => 'How much of the organism databases RAM can hold at once. Below 100% is normal — people rarely use all of it. “Waiting on disk” says whether it hurts: near 0% means the part people use is in RAM. Status follows the waiting.',
    'Data disk used'         => 'The disk holding your databases, genomes and uploads. Above 80%, plan for space before adding big new data.',
];

/** The (i) for a section or tile; '' if there is no help text for it. */
$sysmon_i = function (string $key) use ($sysmon_help): string {
    return isset($sysmon_help[$key]) ? field_help($sysmon_help[$key]) : '';
};

$sysmon_guide = help_modal(
    'sysmon-guide',
    'How to read the System Monitor',
    [
        ['heading' => 'Start here', 'cards' => [
            ['label' => 'The four questions', 'text' => 'Is the server OK now? (top cards) · Do I need to do anything? (Recommendations) · What is using it? (charts down to Slowest) · Do we need more hardware? (Capacity).'],
            ['label' => 'A two-minute weekly check', 'text' => 'Read Recommendations. Switch to “Last 7 days” and glance at the charts for long high stretches. If nothing stands out, you are done.'],
            ['label' => 'Snapshot or history?', 'text' => 'The top cards are the latest one-minute sample. Everything else covers the window you pick: 24 hours, 7 days or 30 days.'],
            ['label' => 'Where the numbers come from', 'text' => 'A small program on the server samples it every minute, and MOOP notes each page it builds. Nothing here slows the site down.'],
        ]],
        ['heading' => 'Words used on this page', 'cards' => [
            ['label' => 'Request', 'text' => 'One thing a browser asked for: a page, an image, a search. One page view is usually one page request plus several small ones.'],
            ['label' => 'PHP worker', 'text' => 'A server process that builds one page at a time. There are up to 50; if all are busy, new visitors wait.'],
            ['label' => 'Warm / cold', 'text' => 'Warm: the data was already in RAM, so the page is fast. Cold: it had to be read from disk first, so the page is slower.'],
            ['label' => 'Working set', 'text' => 'The part of the databases people actually use. If it fits in RAM, the site stays warm; that decides how much RAM is enough.'],
            ['label' => '429 / refused', 'text' => 'A request turned away because one address asked too fast. Normal for crawlers; a real person should never see it.'],
            ['label' => 'Internal / public', 'text' => 'Internal: the institute network, VPN, and anyone logged in. Public: everyone else.'],
            ['label' => 'User agent', 'text' => 'The name a program gives when it asks for something — “Chrome on a Mac”, “Googlebot”, “curl”. The program chooses it, so a crawler can claim to be a browser; treat it as a label, not proof.'],
        ]],
        ['heading' => 'Traffic — who is visiting (one row per kind of program)', 'cards' => [
            ['label' => 'Web browsers', 'text' => 'Chrome, Firefox, Safari, Edge — people using the site. Includes the pictures, styles and scripts each page loads, so one page view counts several times.'],
            ['label' => 'Search engines', 'text' => 'Google, Bing, Baidu, Yandex, DuckDuckGo, Apple and similar, indexing pages for search results. Respect robots.txt.'],
            ['label' => 'AI crawlers', 'text' => 'Bots that collect pages to train or feed AI: GPTBot/ChatGPT, ClaudeBot, Perplexity, CommonCrawl (CCBot), Bytespider, Amazonbot, Meta and others. Zero is normal on an internal-only site.'],
            ['label' => 'Scripts & automated tools', 'text' => 'Command-line tools and code: curl, wget, Python, Java, Go, Node, headless browsers used for testing, and anything calling itself a bot, crawler or spider. On this server most of it is MOOP’s own checks and tests — look at Busiest addresses to see where it came from.'],
            ['label' => 'Unrecognized programs', 'text' => 'Sent a name that matches none of the rows above: unusual or old browsers, phone apps, link previewers (Slack, Teams), monitoring services. Usually small.'],
            ['label' => 'Did not say what it is', 'text' => 'Sent no user agent at all. Every browser sends one, so this is a bare script, a health check or a port scanner. A handful is normal; thousands from Internet addresses are worth a look.'],
        ]],
        ['heading' => 'Traffic — what they asked for', 'cards' => [
            ['label' => 'Pages', 'text' => 'Full pages MOOP builds: gene pages, search, organism pages, admin pages. The most expensive kind for the server.'],
            ['label' => 'AJAX / API', 'text' => 'Small background requests a page makes after it loads — search results, dropdown lists, annotation lookups.'],
            ['label' => 'Genome browser', 'text' => 'JBrowse asking MOOP for its settings and track lists. (The track data itself comes from the tracks server.)'],
            ['label' => 'Exports, downloads, BLAST', 'text' => 'The heavy group: costly pages that get a stricter per-address limit. Listed under Heavy pages.'],
            ['label' => 'Static files', 'text' => 'Files sent as they are — styles, JavaScript, images, fonts, the JBrowse app. Cheap for the server.'],
        ]],
        ['heading' => 'Busiest addresses — the labels', 'cards' => [
            ['label' => 'This server', 'text' => 'The server talking to itself (127.0.0.1, or its own address): tests, health checks, the monitor. Not visitors — ignore it.'],
            ['label' => 'Private network', 'text' => 'A private address (10.x, 172.16–31.x, 192.168.x). These cannot come from the internet — it is someone on your own network, just outside the auto-login ranges (often VPN or another building).'],
            ['label' => 'Internal', 'text' => 'Inside the auto-login ranges in Site Configuration (institute network, VPN). Never rate-limited.'],
            ['label' => 'Internet', 'text' => 'A public address on the internet. If the site is meant to be internal-only and you see these, ask IT how they reach it. Recommendations warns about them.'],
        ]],
        ['heading' => 'Responses (status codes)', 'cards' => [
            ['label' => '2xx', 'text' => 'Success — the page or file was sent.'],
            ['label' => '3xx', 'text' => 'A redirect, for example to the login page. Normal.'],
            ['label' => '4xx', 'text' => 'The request was refused or pointed nowhere: not found, not allowed, or 429 (too fast). Some is always normal.'],
            ['label' => '5xx', 'text' => 'Something broke on the server. Should be near zero; the pages that failed appear in Recommendations.'],
        ]],
        ['heading' => 'Heaviest pages — the columns', 'cards' => [
            ['label' => 'Total time', 'text' => 'All the time the server spent on this page in the window. A fast page used constantly can top this list.'],
            ['label' => 'Typical / Slowest 5% / Slowest', 'text' => 'Typical is the average. Slowest 5% is what the unluckiest 1 in 20 visitors waited. Slowest is the single worst case.'],
            ['label' => 'Memory', 'text' => 'RAM one request used. Peak memory is what can run the server out of RAM when many run at once.'],
            ['label' => 'In database / Cold', 'text' => 'Share of the page’s time spent in the database, and share of its requests that read from disk. High on both: the page waits on data, not code.'],
            ['label' => 'Why slow (Slowest requests)', 'text' => 'Cold database: waited on the disk for data. Database (warm): data was in RAM but the query is slow. PHP / other: not the database.'],
            ['label' => 'Limit', 'text' => 'Which rate limit nginx applies to the page: page, api (background requests), jbrowse (genome browser) or heavy (exports and downloads).'],
        ]],
        ['heading' => 'When to act', 'cards' => [
            ['label' => 'Add RAM', 'text' => 'Many cold requests with high disk wait, memory above about 90%, any swapping, or all PHP workers busy with no room for more.'],
            ['label' => 'Add CPUs', 'text' => 'CPU above 80% for long stretches while memory is fine — after checking Busiest addresses for a crawler.'],
            ['label' => 'Add PHP workers', 'text' => '“All PHP workers busy” keeps appearing and Capacity shows more fit in RAM. The steps are in the Capacity section.'],
            ['label' => 'A crawler', 'text' => 'One Internet address far above the rest in Busiest addresses, or many AI crawlers in Traffic. Rate limits already slow them; Turnstile (Site Configuration) stops them. Scripts from This server or Private network addresses are not crawlers.'],
        ]],
    ],
    ['intro' => 'What each part of this page tells you, what normal looks like here, and when to act.']
);

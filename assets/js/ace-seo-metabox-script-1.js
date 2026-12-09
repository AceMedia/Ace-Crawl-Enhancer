(function() {
            var el = document.getElementById('ace-gsc-perf');
            if (!el || typeof acecrawlAdmin === 'undefined' || !acecrawlAdmin.restUrl) { return; }
            var url = el.getAttribute('data-url');
            var esc = function(s) { var d = document.createElement('div'); d.textContent = (s == null ? '' : String(s)); return d.innerHTML; };
            fetch(acecrawlAdmin.restUrl + 'google/search-console/page-metrics?days=28&url=' + encodeURIComponent(url), {
                headers: { 'X-WP-Nonce': acecrawlAdmin.nonce }
            }).then(function(r) { return r.json(); }).then(function(d) {
                if (!d || d.connected === false) {
                    el.innerHTML = '<p class="description">' + esc((d && d.message) || 'Search performance is unavailable.') + '</p>';
                    return;
                }
                if (!d.impressions) {
                    el.innerHTML = '<p class="description">No search impressions recorded for this page in the last 28 days.</p>';
                    return;
                }
                var html = '<p style="margin:0 0 8px;"><strong>Last 28 days</strong></p>' +
                    '<ul style="margin:0 0 10px;list-style:none;padding:0;">' +
                    '<li>Impressions: <strong>' + esc(d.impressions.toLocaleString()) + '</strong></li>' +
                    '<li>Clicks: <strong>' + esc(d.clicks.toLocaleString()) + '</strong></li>' +
                    '<li>CTR: <strong>' + esc(d.ctr) + '%</strong></li>' +
                    '<li>Avg position: <strong>' + esc(d.position) + '</strong></li>' +
                    '</ul>';
                if (d.top_queries && d.top_queries.length) {
                    html += '<p style="margin:0 0 4px;"><strong>Top queries</strong></p><ol style="margin:0 0 10px;padding-left:18px;">';
                    d.top_queries.slice(0, 5).forEach(function(q) {
                        html += '<li>' + esc(q.query) + ' <span class="description">(pos ' + esc(q.position) + ', ' + esc(q.impressions) + ' impr)</span></li>';
                    });
                    html += '</ol>';
                }
                if (d.hint) {
                    html += '<p class="description" style="border-left:3px solid #a4286a;padding-left:8px;">' + esc(d.hint) + '</p>';
                }
                el.innerHTML = html;
            }).catch(function() {
                el.innerHTML = '<p class="description">Could not load search performance.</p>';
            });
        })();
(function() {
            var box = document.getElementById('ace-gsc-index');
            if (!box || typeof acecrawlAdmin === 'undefined' || !acecrawlAdmin.restUrl) { return; }
            var button = box.querySelector('button');
            var out = box.querySelector('.ace-gsc-index-result');
            var note = function(text) { out.textContent = ''; var p = document.createElement('p'); p.className = 'description'; p.textContent = text; out.appendChild(p); };
            var row = function(list, label, value) {
                if (!value) { return; }
                var li = document.createElement('li'), strong = document.createElement('strong');
                strong.textContent = value;
                li.appendChild(document.createTextNode(label + ': '));
                li.appendChild(strong);
                list.appendChild(li);
            };
            // Asked for, never automatic: Google allows a limited number of inspections a day.
            button.addEventListener('click', function() {
                button.disabled = true;
                note('Asking Google...');
                fetch(acecrawlAdmin.restUrl + 'google/search-console/inspect', {
                    method: 'POST',
                    headers: { 'X-WP-Nonce': acecrawlAdmin.nonce, 'Content-Type': 'application/json' },
                    body: JSON.stringify({ url: box.getAttribute('data-url') })
                }).then(function(r) { return r.json().then(function(d) { return { ok: r.ok, d: d }; }); }).then(function(res) {
                    var d = res.d || {};
                    button.disabled = false;
                    if (!res.ok || d.connected === false) {
                        note(d.message || 'Index status is unavailable.');
                        return;
                    }
                    var list = document.createElement('ul');
                    list.style.cssText = 'margin:6px 0 0;list-style:none;padding:0;';
                    row(list, 'Verdict', d.verdict || 'Unknown');
                    row(list, 'Coverage', d.coverageState || 'Unknown');
                    row(list, 'Last crawl', d.lastCrawlTime ? new Date(d.lastCrawlTime).toLocaleString() : '');
                    row(list, 'Robots.txt', d.robotsTxtState);
                    out.textContent = '';
                    out.appendChild(list);
                }).catch(function() {
                    button.disabled = false;
                    note('Could not load index status.');
                });
            });
        })();

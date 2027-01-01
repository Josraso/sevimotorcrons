(function () {
    var root = document.getElementById("sevimotor_root");
    if (!root) { return; }
    var cfg = JSON.parse(root.getAttribute("data-config"));
    var t = cfg.text;

    function each(nodes, fn) { Array.prototype.forEach.call(nodes, fn); }

    /* ---------- Pestañas (las principales y las de instrucciones) ---------- */
    function openTab(link) {
        var pane = document.getElementById(link.getAttribute("href").slice(1));
        each(link.parentNode.parentNode.children, function (li) { li.classList.remove("active"); });
        link.parentNode.classList.add("active");
        each(pane.parentNode.children, function (p) { p.classList.toggle("active", p === pane); });
    }
    each(root.querySelectorAll(".sm-tabs a"), function (link) {
        link.addEventListener("click", function (e) {
            e.preventDefault();
            openTab(link);
            if (link.hasAttribute("data-sm-main") && window.history.replaceState) {
                window.history.replaceState(null, "", window.location.pathname + window.location.search + link.getAttribute("href"));
            }
        });
    });
    // Al recargar la página se vuelve a la pestaña en la que se estaba
    if (cfg.tab === "crons") {
        each(root.querySelectorAll("a[data-sm-main]"), function (link) {
            if (link.getAttribute("href") === window.location.hash) { openTab(link); }
        });
    }

    /* ---------- Botones "Copiar" ---------- */
    each(root.querySelectorAll(".sm-copy-btn"), function (btn) {
        btn.addEventListener("click", function () {
            var src = btn.closest(".input-group").querySelector(".sm-copy-src");
            var done = function () {
                var original = btn.innerHTML;
                btn.innerHTML = "<i class=\"icon-check\"></i> " + t.copied;
                setTimeout(function () { btn.innerHTML = original; }, 1500);
            };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(src.value).then(done);
            } else {
                src.select();
                try { document.execCommand("copy"); done(); } catch (err) {}
            }
        });
    });

    /* ---------- Lista de crons: cada uno es un <tbody> con su línea y su edición ---------- */
    var form = document.getElementById("sevimotor_crons_form");
    var table = document.getElementById("sevimotor_urls_table");
    var template = document.getElementById("sevimotor_row_template");
    var emptyRow = document.getElementById("sevimotor_empty_row");
    var noMatch = document.getElementById("sevimotor_no_match");
    var search = document.getElementById("sevimotor_search");
    var filter = document.getElementById("sevimotor_filter");
    var count = document.getElementById("sevimotor_count");
    var nextKey = 1000000;
    var leaving = false;

    function crons() { return table.querySelectorAll("tbody.sm-cron"); }
    function field(cron, name) { return cron.querySelector("[data-f=\"" + name + "\"]"); }
    function plain(text) {
        text = text.toLowerCase();
        return text.normalize ? text.normalize("NFD").replace(/[\u0300-\u036f]/g, "") : text;
    }

    function post(data, done) {
        var xhr = new XMLHttpRequest();
        xhr.open("POST", cfg.url);
        xhr.setRequestHeader("Content-Type", "application/x-www-form-urlencoded");
        xhr.setRequestHeader("X-Requested-With", "XMLHttpRequest");
        xhr.onloadend = function () {
            var answer = null;
            try { answer = JSON.parse(xhr.responseText); } catch (err) {}
            done(answer && answer.text !== undefined ? answer : null, xhr.status);
        };
        xhr.send(Object.keys(data).map(function (k) { return k + "=" + encodeURIComponent(data[k]); }).join("&"));
    }

    function message(cron, css, text) {
        var box = cron.querySelector(".sm-run-result");
        box.className = "sm-msg sm-run-result " + css;
        box.textContent = text;
    }

    /** Lo que se ve en la línea, tal como lo manda el servidor */
    function paint(cron, cells) {
        cron.setAttribute("data-state", cells.state);
        ["when", "last", "next", "problem"].forEach(function (name) {
            cron.querySelector(".sm-c-" + name).innerHTML = cells[name];
        });
        refresh();
    }

    /** Contador, buscador y filtro */
    function refresh() {
        var total = 0, errors = 0, off = 0, shown = 0;
        var words = plain(search.value.trim());
        each(crons(), function (cron) {
            var state = cron.getAttribute("data-state");
            total++;
            if (state === "error") { errors++; }
            if (state === "off") { off++; }
            var match = (words === "" || plain(field(cron, "name").value + " " + field(cron, "url").value).indexOf(words) !== -1)
                && (filter.value === "" || filter.value === state);
            // Uno a medio editar no se esconde
            match = match || isDirty(cron);
            cron.style.display = match ? "" : "none";
            if (match) { shown++; }
        });
        count.textContent = total + " " + (total === 1 ? t.cron : t.crons);
        if (off) { count.textContent += ", " + off + " " + (off === 1 ? t.off1 : t.off); }
        if (errors) {
            var bad = document.createElement("span");
            bad.className = "label label-danger";
            bad.style.marginLeft = "8px";
            bad.textContent = errors + " " + t.withError;
            count.appendChild(bad);
        }
        emptyRow.style.display = total === 0 ? "" : "none";
        noMatch.style.display = total > 0 && shown === 0 ? "" : "none";
    }

    function changed(el) {
        if (el.tagName === "SELECT") {
            return !el.options[el.selectedIndex] || !el.options[el.selectedIndex].defaultSelected;
        }
        return el.value !== el.defaultValue;
    }

    function isDirty(cron) {
        // data-retry: se repinta tras un error al guardar, así que aún no está guardado
        return cron.hasAttribute("data-new") || cron.hasAttribute("data-retry") || Array.prototype.some.call(cron.querySelectorAll("[data-f]"), changed);
    }

    function applyFreq(cron) {
        var freq = field(cron, "freq").value;
        var show = {
            interval: freq === "minutes" || freq === "hours",
            weekday: freq === "weekly",
            monthday: freq === "monthly",
            time: freq === "daily" || freq === "weekly" || freq === "monthly"
        };
        each(cron.querySelectorAll("[data-show]"), function (el) {
            el.style.display = show[el.getAttribute("data-show")] ? "inline-block" : "none";
        });
        cron.querySelector(".sm-f-unit").textContent = freq === "hours" ? t.hours : t.minutes;
    }

    function openEdit(cron, open) {
        cron.querySelector(".sm-edit").style.display = open ? "" : "none";
    }

    function setEnabled(cron, on) {
        cron.querySelector(".switch input[value=\"" + (on ? 1 : 0) + "\"]").checked = true;
    }

    function addCron(source) {
        var cron = template.content.querySelector("tbody").cloneNode(true);
        cron.innerHTML = cron.innerHTML.split("__ROWKEY__").join(nextKey++);
        cron.removeAttribute("data-retry");
        cron.setAttribute("data-new", "1");
        if (source) {
            each(source.querySelectorAll("[data-f]"), function (el) {
                field(cron, el.getAttribute("data-f")).value = el.value;
            });
            var name = field(source, "name").value;
            field(cron, "name").value = (name !== "" ? name + " " : "") + t.copy;
            setEnabled(cron, source.querySelector(".switch input[value=\"1\"]").checked);
            table.insertBefore(cron, source.nextSibling);
        } else {
            table.insertBefore(cron, noMatch);
        }
        bind(cron);
        openEdit(cron, true);
        refresh();
        cron.scrollIntoView({block: "nearest"});
        field(cron, source ? "url" : "name").focus();
    }

    function bind(cron) {
        var key = cron.getAttribute("data-key");

        applyFreq(cron);
        field(cron, "freq").addEventListener("change", function () { applyFreq(cron); });

        each(cron.querySelectorAll(".sm-open"), function (el) {
            el.addEventListener("click", function () {
                openEdit(cron, cron.querySelector(".sm-edit").style.display === "none");
            });
        });

        cron.querySelector(".sm-cancel").addEventListener("click", function () {
            if (cron.hasAttribute("data-new")) {
                table.removeChild(cron);
                refresh();
                return;
            }
            each(cron.querySelectorAll("[data-f]"), function (el) {
                if (el.tagName === "SELECT") {
                    each(el.options, function (o) { o.selected = o.defaultSelected; });
                } else {
                    el.value = el.defaultValue;
                }
            });
            applyFreq(cron);
            openEdit(cron, false);
            refresh();
        });

        cron.querySelector(".sm-visit").addEventListener("click", function () {
            var url = field(cron, "url").value.trim();
            if (/^https?:\/\//i.test(url)) { window.open(url, "_blank", "noopener"); }
        });

        cron.querySelector(".sm-duplicate").addEventListener("click", function () { addCron(cron); });

        cron.querySelector(".sm-remove").addEventListener("click", function () {
            var isNew = cron.hasAttribute("data-new");
            if (field(cron, "url").value.trim() !== "" && !window.confirm(isNew ? t.removeNew : t.remove)) { return; }
            table.removeChild(cron);
            refresh();
            if (!isNew) {
                leaving = true;
                form.submit();
            }
        });

        var run = cron.querySelector(".sm-run-now");
        if (run) {
            run.addEventListener("click", function () {
                if (isDirty(cron)) {
                    message(cron, "text-warning", t.unsaved);
                    return;
                }
                run.disabled = true;
                message(cron, "text-muted", t.running);
                post({sevimotor_run_now: 1, sevimotor_key: key}, function (answer, status) {
                    run.disabled = false;
                    if (!answer) {
                        message(cron, "text-warning", t.lost + " (HTTP " + status + ")");
                        return;
                    }
                    message(cron, answer.ok ? "text-success" : "text-danger", answer.text);
                    if (answer.cells) { paint(cron, answer.cells); }
                });
            });
        }

        // En los guardados se activa o desactiva al momento; en los nuevos, al guardar
        if (key !== null) {
            each(cron.querySelectorAll(".switch input"), function (input) {
                input.addEventListener("change", function () {
                    if (!input.checked) { return; }
                    var on = input.value === "1";
                    post({sevimotor_toggle: 1, sevimotor_key: key, sevimotor_on: on ? 1 : 0}, function (answer, status) {
                        if (answer && answer.ok) {
                            message(cron, "", "");
                            paint(cron, answer.cells);
                            return;
                        }
                        setEnabled(cron, !on);
                        message(cron, "text-danger", answer ? answer.text : t.toggleLost + " (HTTP " + status + ")");
                    });
                });
            });
        }
    }

    each(crons(), bind);
    document.getElementById("sevimotor_add_row").addEventListener("click", function () { addCron(null); });
    search.addEventListener("input", refresh);
    search.addEventListener("keydown", function (e) { if (e.key === "Enter") { e.preventDefault(); } });
    filter.addEventListener("change", refresh);
    form.addEventListener("submit", function () { leaving = true; });
    window.addEventListener("beforeunload", function (e) {
        if (!leaving && Array.prototype.some.call(crons(), isDirty)) {
            e.preventDefault();
            e.returnValue = "";
        }
    });
    refresh();
})();

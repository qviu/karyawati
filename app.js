(() => {
  "use strict";

  const API = window.KARYAWATI_API;
  const STORE = "karyawati-chat-v1";
  const MAX_HISTORY = 30;

  const $ = (s) => document.querySelector(s);
  const chatEl = $("#chat");
  const welcome = $("#welcome");
  const form = $("#form");
  const input = $("#q");
  const sendBtn = $("#send");
  const stopBtn = $("#stop");
  const newBtn = $("#newChat");

  /** @type {{role:"user"|"assistant", content:string}[]} */
  let history = [];
  let controller = null;

  try { history = JSON.parse(localStorage.getItem(STORE) || "[]"); } catch { history = []; }

  // ---------- Markdown sederhana dan aman (teks di-escape dulu) ----------
  const esc = (s) => s.replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));

  function inline(s) {
    const codes = [];
    s = s.replace(/`([^`\n]+)`/g, (_, c) => { codes.push(c); return "\u0000" + (codes.length - 1) + "\u0000"; });
    s = esc(s);
    s = s.replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g, '<a href="$2" target="_blank" rel="noopener nofollow">$1</a>');
    s = s.replace(/\*\*(.+?)\*\*/g, "<strong>$1</strong>");
    s = s.replace(/(^|[^*\w])\*(?!\s)(.+?)\*(?!\w)/g, "$1<em>$2</em>");
    s = s.replace(/(^|\W)_(?!\s)(.+?)_(?!\w)/g, "$1<em>$2</em>");
    s = s.replace(/\u0000(\d+)\u0000/g, (_, i) => "<code>" + esc(codes[+i]) + "</code>");
    return s;
  }

  function md(src) {
    const lines = src.replace(/\r/g, "").split("\n");
    let out = "", i = 0;
    const isTableSep = (l) => /^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)*\|?\s*$/.test(l);
    const cells = (l) => l.trim().replace(/^\||\|$/g, "").split("|").map((c) => inline(c.trim()));

    while (i < lines.length) {
      const line = lines[i];
      if (/^```/.test(line)) {
        const buf = [];
        i++;
        while (i < lines.length && !/^```/.test(lines[i])) buf.push(lines[i++]);
        i++;
        out += "<pre><code>" + esc(buf.join("\n")) + "</code></pre>";
        continue;
      }
      if (!line.trim()) { i++; continue; }
      let m;
      if ((m = line.match(/^(#{1,6})\s+(.*)$/))) {
        const lvl = Math.min(4, m[1].length + 1);
        out += `<h${lvl}>${inline(m[2])}</h${lvl}>`;
        i++; continue;
      }
      if (/^\s*([-*_])\s*\1\s*\1[\s\1]*$/.test(line)) { out += "<hr>"; i++; continue; }
      if (line.includes("|") && i + 1 < lines.length && isTableSep(lines[i + 1])) {
        let t = "<table><thead><tr>" + cells(line).map((c) => `<th>${c}</th>`).join("") + "</tr></thead><tbody>";
        i += 2;
        while (i < lines.length && lines[i].includes("|") && lines[i].trim()) {
          t += "<tr>" + cells(lines[i]).map((c) => `<td>${c}</td>`).join("") + "</tr>";
          i++;
        }
        out += t + "</tbody></table>";
        continue;
      }
      if (/^>\s?/.test(line)) {
        const buf = [];
        while (i < lines.length && /^>\s?/.test(lines[i])) buf.push(lines[i++].replace(/^>\s?/, ""));
        out += "<blockquote>" + md(buf.join("\n")) + "</blockquote>";
        continue;
      }
      if (/^\s*([-*+]|\d+[.)])\s+/.test(line)) {
        const ordered = /^\s*\d+[.)]\s+/.test(line);
        const start = ordered ? parseInt(line, 10) : 1;
        let html = ordered ? `<ol${start !== 1 ? ` start="${start}"` : ""}>` : "<ul>";
        while (i < lines.length && (/^\s*([-*+]|\d+[.)])\s+/.test(lines[i]) || (/^\s{2,}\S/.test(lines[i])))) {
          const l = lines[i];
          if (/^\s{2,}([-*+]|\d+[.)])\s+/.test(l) || /^\s{2,}\S/.test(l) && !/^\s*([-*+]|\d+[.)])\s+/.test(l)) {
            // baris lanjutan / sub-butir: tempelkan ke butir sebelumnya
            const sub = l.trim().replace(/^([-*+]|\d+[.)])\s+/, "• ");
            html = html.replace(/<\/li>$/, "<br>" + inline(sub) + "</li>");
          } else {
            html += "<li>" + inline(l.replace(/^\s*([-*+]|\d+[.)])\s+/, "")) + "</li>";
          }
          i++;
        }
        out += html + (ordered ? "</ol>" : "</ul>");
        continue;
      }
      const buf = [];
      while (i < lines.length && lines[i].trim() && !/^(```|#{1,6}\s|>|\s*([-*+]|\d+[.)])\s+)/.test(lines[i])) buf.push(lines[i++]);
      if (!buf.length) buf.push(lines[i++]);
      out += "<p>" + buf.map(inline).join("<br>") + "</p>";
    }
    return out;
  }

  // ---------- Tampilan ----------
  function save() {
    try { localStorage.setItem(STORE, JSON.stringify(history.slice(-60))); } catch { /* penuh */ }
  }

  function updateChrome() {
    const has = history.length > 0 || chatEl.children.length > 0;
    welcome.hidden = has;
    newBtn.hidden = !has;
  }

  function addUser(text) {
    const d = document.createElement("div");
    d.className = "msg user";
    d.textContent = text;
    chatEl.appendChild(d);
    return d;
  }

  function addAI(text = "") {
    const d = document.createElement("div");
    d.className = "msg ai";
    d.innerHTML = '<div class="who"><img src="img/maskot.svg" alt="" width="22" height="22">Karyawati AI</div><div class="body"></div>';
    const body = d.querySelector(".body");
    if (text) body.innerHTML = md(text);
    else body.innerHTML = '<div class="typing" aria-label="Sedang mengetik"><span></span><span></span><span></span></div>';
    chatEl.appendChild(d);
    return d;
  }

  function addTools(el, text) {
    const t = document.createElement("div");
    t.className = "tools";
    const b = document.createElement("button");
    b.type = "button";
    b.textContent = "Salin";
    b.onclick = async () => {
      try { await navigator.clipboard.writeText(text); b.textContent = "Tersalin ✓"; }
      catch { b.textContent = "Gagal menyalin"; }
      setTimeout(() => (b.textContent = "Salin"), 1500);
    };
    t.appendChild(b);
    el.appendChild(t);
  }

  function scrollDown(force) {
    const nearBottom = window.innerHeight + window.scrollY >= document.body.scrollHeight - 160;
    if (force || nearBottom) window.scrollTo({ top: document.body.scrollHeight });
  }

  function render() {
    chatEl.innerHTML = "";
    for (const m of history) {
      if (m.role === "user") addUser(m.content);
      else addTools(addAI(m.content), m.content);
    }
    updateChrome();
    scrollDown(true);
  }

  function busy(on) {
    sendBtn.hidden = on;
    stopBtn.hidden = !on;
    input.disabled = false;
  }

  function autosize() {
    input.style.height = "auto";
    input.style.height = Math.min(input.scrollHeight, 200) + "px";
    sendBtn.disabled = !input.value.trim();
  }

  // ---------- Kirim pertanyaan ----------
  async function ask(text) {
    text = text.trim();
    if (!text || controller) return;

    history.push({ role: "user", content: text });
    save();
    addUser(text);
    updateChrome();
    input.value = "";
    autosize();

    const el = addAI();
    const body = el.querySelector(".body");
    scrollDown(true);

    let answer = "";
    let note = "";
    let error = "";
    controller = new AbortController();
    busy(true);

    try {
      if (!API) throw new Error("Alamat layanan AI belum diatur.");
      const res = await fetch(API, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ messages: history.slice(-MAX_HISTORY) }),
        signal: controller.signal,
      });

      if (!res.ok || !res.body) {
        let msg = "Layanan AI sedang tidak dapat dihubungi. Silakan coba lagi.";
        try { const j = await res.json(); if (j.error) msg = j.error; } catch { /* bukan JSON */ }
        throw new Error(msg);
      }

      const reader = res.body.getReader();
      const dec = new TextDecoder();
      let buf = "";
      let frame = 0;
      const paint = () => {
        frame = 0;
        body.innerHTML = md(answer) || body.innerHTML;
        scrollDown(false);
      };

      for (;;) {
        const { value, done } = await reader.read();
        if (done) break;
        buf += dec.decode(value, { stream: true });
        let idx;
        while ((idx = buf.indexOf("\n\n")) >= 0) {
          const chunk = buf.slice(0, idx);
          buf = buf.slice(idx + 2);
          for (const line of chunk.split("\n")) {
            if (!line.startsWith("data:")) continue;
            let ev;
            try { ev = JSON.parse(line.slice(5)); } catch { continue; }
            if (ev.t) answer += ev.t;
            if (ev.note) note = ev.note;
            if (ev.error) error = ev.error;
          }
        }
        if (answer && !frame) frame = requestAnimationFrame(paint);
      }
      if (frame) cancelAnimationFrame(frame);
    } catch (e) {
      if (e.name === "AbortError") note = note || "Jawaban dihentikan.";
      else error = e.message === "Failed to fetch"
        ? "Tidak dapat terhubung ke layanan AI. Periksa koneksi internet Anda lalu coba lagi."
        : e.message;
    } finally {
      controller = null;
      busy(false);
    }

    body.innerHTML = answer ? md(answer) : "";
    if (note) body.insertAdjacentHTML("beforeend", `<p class="note">${esc(note)}</p>`);
    if (error) body.insertAdjacentHTML("beforeend", `<p class="error">${esc(error)}</p>`);

    if (answer) {
      history.push({ role: "assistant", content: answer });
      addTools(el, answer);
    } else {
      // tanpa jawaban: buang pertanyaan dari riwayat agar bisa dikirim ulang
      history.pop();
      if (!error && !note) body.innerHTML = '<p class="error">Tidak ada jawaban. Silakan coba lagi.</p>';
      input.value = text;
      autosize();
    }
    save();
    scrollDown(false);
    input.focus();
  }

  // ---------- Peristiwa ----------
  form.addEventListener("submit", (e) => { e.preventDefault(); ask(input.value); });
  input.addEventListener("input", autosize);
  input.addEventListener("keydown", (e) => {
    if (e.key === "Enter" && !e.shiftKey && !e.isComposing && window.matchMedia("(pointer: fine)").matches) {
      e.preventDefault();
      form.requestSubmit();
    }
  });
  stopBtn.addEventListener("click", () => controller && controller.abort());
  newBtn.addEventListener("click", () => {
    if (controller) controller.abort();
    history = [];
    save();
    render();
    input.focus();
  });
  $("#chips").addEventListener("click", (e) => {
    const b = e.target.closest("button[data-q]");
    if (b) ask(b.dataset.q);
  });

  render();
  autosize();
})();

// Scale Randomizer: sheet music as a PDF to download, made in the browser with no library. OSMD draws the score
// again off screen in US Letter pages (its "Letter_P" page format, so it breaks lines and pages itself); each
// page's SVG is drawn on a canvas at print resolution with a heading and page number, saved as a JPEG, and the
// JPEGs are put into a small PDF written here (one image per page, which PDF readers take as it is). Used by
// randomizer.js for etudes (and uses its keepTextInside()).

const sheetPdf = (() => {
  const PAGE = { width: 816, height: 1056 };   // US Letter at 96 px per inch (OSMD's size for "Letter_P")
  const POINTS = { width: 612, height: 792 };  // the same in PDF points
  const SCALE = 2.5;                           // canvas pixels per page pixel: 240 dpi
  const ZOOM = 0.85;
  const FONT = '"Times New Roman", Times, serif';
  const SOURCE = `${location.host.replace(/^www\./, "")}/randomizer`;   // barrven.com/randomizer on the live site

  // --- Drawing the pages ---

  // Splits text into lines no wider than `width` on the canvas
  function wrap(ctx, text, width) {
    const lines = [];
    let line = "";
    text.split(" ").forEach((word) => {
      const next = line === "" ? word : `${line} ${word}`;
      if (line !== "" && ctx.measureText(next).width > width) {
        lines.push(line);
        line = word;
      } else {
        line = next;
      }
    });
    if (line !== "") lines.push(line);
    return lines;
  }

  // The heading of the first page: how much room it needs, in page pixels, and how to draw it
  function heading(title, subtitle) {
    const ctx = document.createElement("canvas").getContext("2d");
    const width = PAGE.width - 120;
    ctx.font = `13px ${FONT}`;
    const lines = subtitle ? wrap(ctx, subtitle, width).slice(0, 4) : [];
    return {
      height: 44 + 30 + lines.length * 17 + 16,
      draw(page) {
        page.textAlign = "center";
        page.fillStyle = "#000";
        page.font = `bold 22px ${FONT}`;
        page.fillText(title, PAGE.width / 2, 44 + 22, PAGE.width - 80);
        page.font = `13px ${FONT}`;
        page.fillStyle = "#333";
        lines.forEach((line, i) => page.fillText(line, PAGE.width / 2, 44 + 30 + 13 + i * 17));
      },
    };
  }

  function svgImage(svg) {
    const text = new XMLSerializer().serializeToString(svg);
    const img = new Image();
    img.src = `data:image/svg+xml;charset=utf-8,${encodeURIComponent(text)}`;
    return img.decode().then(() => img);
  }

  function jpeg(canvas) {
    return new Promise((resolve, reject) => {
      canvas.toBlob((blob) => {
        if (!blob) {
          reject(new Error("The page could not be drawn."));
          return;
        }
        blob.arrayBuffer().then((buffer) => resolve(new Uint8Array(buffer)), reject);
      }, "image/jpeg", 0.9);
    });
  }

  async function page(svg, number, count, title, head) {
    const canvas = document.createElement("canvas");
    canvas.width = Math.round(PAGE.width * SCALE);
    canvas.height = Math.round(PAGE.height * SCALE);
    const ctx = canvas.getContext("2d");
    ctx.fillStyle = "#fff";
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(await svgImage(svg), 0, 0, canvas.width, canvas.height);
    ctx.scale(SCALE, SCALE);
    if (number === 1) {
      head.draw(ctx);
    } else {
      ctx.textAlign = "left";
      ctx.fillStyle = "#555";
      ctx.font = `italic 12px ${FONT}`;
      ctx.fillText(title, 60, 40, PAGE.width - 200);
    }
    // Where the PDF came from, at the foot of every page
    ctx.textAlign = "left";
    ctx.fillStyle = "#555";
    ctx.font = `12px ${FONT}`;
    ctx.fillText(`Downloaded from ${SOURCE}`, 60, PAGE.height - 26);
    if (count > 1) {
      ctx.textAlign = "right";
      ctx.fillStyle = "#555";
      ctx.font = `12px ${FONT}`;
      ctx.fillText(`Page ${number} of ${count}`, PAGE.width - 60, number === 1 ? PAGE.height - 26 : 40);
    }
    return { bytes: await jpeg(canvas), width: canvas.width, height: canvas.height };
  }

  // Draws the score in pages off screen and returns each page as a JPEG
  async function pages(xml, title, subtitle, options) {
    const head = heading(title, subtitle);
    const box = document.createElement("div");
    box.style.position = "fixed";
    box.style.left = "-20000px";
    box.style.top = "0";
    box.style.width = `${PAGE.width}px`;
    document.body.appendChild(box);
    try {
      const osmd = new opensheetmusicdisplay.OpenSheetMusicDisplay(box, {
        autoResize: false,
        backend: "svg",
        drawTitle: false,
        drawPartNames: false,
        drawingParameters: "compact",
        pageFormat: "Letter_P",
        pageBackgroundColor: "#FFFFFF",
        ...options,
      });
      // Page margins are in OSMD units (10 px at zoom 1): room for the heading at the top of every page (later
      // pages carry a short running heading there), and an inch at the sides
      const unit = 10 * ZOOM;
      osmd.EngravingRules.PageTopMargin = head.height / unit;
      osmd.EngravingRules.PageTopMarginNarrow = head.height / unit;   // the one used when no title is drawn
      osmd.EngravingRules.PageBottomMargin = 90 / unit;   // room for the footer and for a slur below the last line
      osmd.EngravingRules.PageLeftMargin = 60 / unit;
      osmd.EngravingRules.PageRightMargin = 60 / unit;
      await osmd.load(xml);
      osmd.zoom = ZOOM;
      osmd.render();
      keepTextInside(box, osmd.EngravingRules.PageLeftMargin * 5);   // labels may reach halfway into the margin
      const svgs = [...box.querySelectorAll("svg")];
      if (svgs.length === 0) throw new Error("Nothing was drawn.");
      const out = [];
      for (let i = 0; i < svgs.length; i++) {
        out.push(await page(svgs[i], i + 1, svgs.length, title, head));
      }
      return out;
    } finally {
      box.remove();
    }
  }

  // --- Writing the PDF ---

  const encoder = new TextEncoder();

  // A PDF text string that any reader shows correctly: UTF-16BE in hex, with a byte order mark
  function pdfText(text) {
    let hex = "FEFF";
    for (const char of text) {
      const code = char.codePointAt(0);
      const units = code > 0xffff
        ? [0xd800 + ((code - 0x10000) >> 10), 0xdc00 + ((code - 0x10000) & 0x3ff)]
        : [code];
      units.forEach((unit) => {
        hex += unit.toString(16).toUpperCase().padStart(4, "0");
      });
    }
    return `<${hex}>`;
  }

  // One JPEG per page, each filling its page. Objects: 1 catalog, 2 page tree, 3 document info, then for each
  // page its page object, content stream and image.
  function pdf(images, title) {
    const chunks = [];
    const offsets = [];
    let length = 0;
    const push = (data) => {
      const bytes = typeof data === "string" ? encoder.encode(data) : data;
      chunks.push(bytes);
      length += bytes.length;
    };
    const object = (number, ...parts) => {
      offsets[number] = length;
      push(`${number} 0 obj\n`);
      parts.forEach(push);
      push("\nendobj\n");
    };
    const pageNumber = (i) => 4 + i * 3;

    push("%PDF-1.4\n");
    push(new Uint8Array([0x25, 0xe2, 0xe3, 0xcf, 0xd3, 0x0a]));   // marks the file as binary
    object(1, "<< /Type /Catalog /Pages 2 0 R >>");
    object(2, `<< /Type /Pages /Count ${images.length} /Kids [${images.map((_, i) => `${pageNumber(i)} 0 R`).join(" ")}] >>`);
    object(3, `<< /Title ${pdfText(title)} /Producer (barrven.com Scale Randomizer) >>`);
    images.forEach((image, i) => {
      const n = pageNumber(i);
      const content = `q ${POINTS.width} 0 0 ${POINTS.height} 0 0 cm /Im0 Do Q`;
      object(n, `<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${POINTS.width} ${POINTS.height}] /Resources << /XObject << /Im0 ${n + 2} 0 R >> >> /Contents ${n + 1} 0 R >>`);
      object(n + 1, `<< /Length ${content.length} >>\nstream\n${content}\nendstream`);
      object(n + 2,
        `<< /Type /XObject /Subtype /Image /Width ${image.width} /Height ${image.height} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ${image.bytes.length} >>\nstream\n`,
        image.bytes,
        "\nendstream");
    });

    const count = 4 + images.length * 3;
    const xref = length;
    push(`xref\n0 ${count}\n0000000000 65535 f \n`);
    for (let i = 1; i < count; i++) {
      push(`${String(offsets[i]).padStart(10, "0")} 00000 n \n`);
    }
    push(`trailer\n<< /Size ${count} /Root 1 0 R /Info 3 0 R >>\nstartxref\n${xref}\n%%EOF\n`);
    return new Blob(chunks, { type: "application/pdf" });
  }

  function save(blob, fileName) {
    const url = URL.createObjectURL(blob);
    const link = document.createElement("a");
    link.href = url;
    link.download = fileName;
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 60000);
  }

  return {
    // Makes the PDF and returns it as a Blob
    async make({ xml, title, subtitle, options }) {
      return pdf(await pages(xml, title, subtitle || "", options || {}), title);
    },
    // Makes the PDF and downloads it
    async download(args) {
      save(await this.make(args), args.fileName || "sheet-music.pdf");
    },
  };
})();

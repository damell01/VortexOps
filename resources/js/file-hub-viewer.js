// File Hub PDF viewer. Loaded on demand the first time a PDF preview opens.
//
// The file comes from the File Hub's own inline route, which checks access on
// every request. pdf.js parses on the main thread (same reason as the guide
// flipbook: Apache serves .mjs with the wrong MIME type for a module worker),
// and only the page on screen is drawn, so long PDFs stay responsive.
import * as pdfjs from 'pdfjs-dist';
import * as pdfjsWorker from 'pdfjs-dist/build/pdf.worker.min.mjs';

globalThis.pdfjsWorker = pdfjsWorker;

export async function mountPdf(canvas, src, onState) {
    const task = pdfjs.getDocument({ url: src, withCredentials: true, isEvalSupported: false, enableXfa: false });
    const doc = await task.promise;
    let page = 1;
    let zoom = 1;
    let rendering = null;
    let destroyed = false;

    const draw = async () => {
        if (destroyed) return;
        if (rendering) { try { rendering.cancel(); } catch {} }
        const pdfPage = await doc.getPage(page);
        // Fit the page to the viewer, but not wider than a comfortable reading width.
        const box = Math.min(canvas.parentElement.clientWidth || 800, 980);
        const base = pdfPage.getViewport({ scale: 1 });
        const fit = Math.max(0.2, (box - 2) / base.width);
        const scale = fit * zoom;
        const ratio = window.devicePixelRatio || 1;
        const viewport = pdfPage.getViewport({ scale: scale * ratio });
        canvas.width = Math.floor(viewport.width);
        canvas.height = Math.floor(viewport.height);
        canvas.style.width = `${Math.floor(viewport.width / ratio)}px`;
        canvas.style.height = `${Math.floor(viewport.height / ratio)}px`;
        rendering = pdfPage.render({ canvasContext: canvas.getContext('2d'), viewport });
        try { await rendering.promise; } catch (e) { if (e?.name !== 'RenderingCancelledException') throw e; }
        rendering = null;
        onState({ page, pages: doc.numPages, zoom });
    };

    const resize = new ResizeObserver(() => { if (zoom === 1) draw(); });
    resize.observe(canvas.parentElement);

    await draw();

    return {
        go(n) { page = Math.min(doc.numPages, Math.max(1, n)); return draw(); },
        zoomBy(f) { zoom = Math.min(4, Math.max(0.5, Math.round(zoom * f * 100) / 100)); return draw(); },
        fit() { zoom = 1; return draw(); },
        destroy() { destroyed = true; resize.disconnect(); doc.destroy(); },
    };
}

// R7.8: prints a report through the browser's own print dialog.
// Only the report is printed: it is loaded into a hidden frame so the page behind it stays out. Nothing is stored or sent.
window.printReport = function (reportHtml) {
    const frame = document.createElement('iframe');
    const styles = Array.from(document.querySelectorAll('link[rel="stylesheet"], style'), (node) => node.outerHTML).join('');

    frame.className = 'fixed h-0 w-0 border-0 invisible';
    frame.onload = () => {
        frame.contentWindow.focus();
        frame.contentWindow.print();

        // Removed once the dialog has had its chance to read the frame.
        setTimeout(() => frame.remove(), 60000);
    };
    frame.srcdoc = '<!doctype html><html><head><meta charset="utf-8"><title>Report</title>' + styles + '</head><body class="m-0">' + reportHtml + '</body></html>';

    document.body.appendChild(frame);
};

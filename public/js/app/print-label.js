// R8.2: prints a blood unit label through the browser's own print dialog; R4.2.10: and a batch's receiving copy, which names itself.
// Only the label is printed: it is loaded into a hidden frame so the page behind it stays out.
window.printUnitLabel = function (labelHtml, title) {
    const frame = document.createElement('iframe');

    frame.style.cssText = 'position:fixed;width:0;height:0;border:0;visibility:hidden';
    frame.onload = () => {
        frame.contentWindow.focus();
        frame.contentWindow.print();

        // Removed once the dialog has had its chance to read the frame.
        setTimeout(() => frame.remove(), 60000);
    };
    frame.srcdoc = '<!doctype html><html><head><meta charset="utf-8"><title>' + (title || 'Blood unit label') + '</title></head><body style="margin:0">' + labelHtml + '</body></html>';

    document.body.appendChild(frame);
};

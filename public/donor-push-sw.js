/*
 * R6.1 (B176, B178): the service worker's old address. Browsers that turned push on before it served every panel still run
 * this file; it now hands over to the shared one, so they are updated the next time the browser checks.
 */
importScripts('/push-sw.js');

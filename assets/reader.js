/* global newspaperArchiveReader */
( function () {
	var config = window.newspaperArchiveReader;
	var MAX_PIXELS = 12000000; // Stay below mobile browsers' canvas limits.

	function setup( root, pdfjs ) {
		var stage = root.querySelector( '.na-stage' );
		var canvas = root.querySelector( 'canvas' );
		var status = root.querySelector( '.na-status' );
		var counter = root.querySelector( '.na-page' );
		var prev = root.querySelector( '.na-prev' );
		var next = root.querySelector( '.na-next' );
		var zoomOut = root.querySelector( '.na-zoom-out' );
		var zoomIn = root.querySelector( '.na-zoom-in' );
		var doc = null;
		var number = 1;
		var zoom = 1;
		var task = null;
		var request = 0;

		function fail() {
			root.dataset.state = 'error';
			status.textContent = config.error;
			status.hidden = false;
		}

		function update() {
			counter.textContent = number + ' / ' + doc.numPages;
			prev.disabled = number <= 1;
			next.disabled = number >= doc.numPages;
			zoomOut.disabled = zoom <= 1;
			zoomIn.disabled = zoom >= 4;
		}

		function render() {
			var current = ++request;
			root.dataset.state = 'loading';
			update();
			if ( task ) {
				task.cancel();
			}
			doc.getPage( number ).then( function ( page ) {
				if ( current !== request ) {
					return;
				}
				var base = page.getViewport( { scale: 1 } );
				var scale = ( stage.clientWidth / base.width ) * zoom;
				var viewport = page.getViewport( { scale: scale } );
				var ratio = Math.min( window.devicePixelRatio || 1, Math.sqrt( MAX_PIXELS / ( viewport.width * viewport.height ) ) );
				canvas.width = Math.floor( viewport.width * ratio );
				canvas.height = Math.floor( viewport.height * ratio );
				canvas.style.width = Math.floor( viewport.width ) + 'px';
				canvas.style.height = Math.floor( viewport.height ) + 'px';
				task = page.render( { canvas: canvas, viewport: viewport, transform: [ ratio, 0, 0, ratio, 0, 0 ] } );
				return task.promise.then( function () {
					if ( current === request ) {
						status.hidden = true;
						root.dataset.state = 'ready';
					}
				} );
			} ).catch( function () {
				// A cancelled render is expected when the reader moves on quickly.
				if ( current === request ) {
					fail();
				}
			} );
		}

		function go( step ) {
			var target = number + step;
			if ( doc && target >= 1 && target <= doc.numPages ) {
				number = target;
				stage.scrollTop = 0;
				stage.scrollLeft = 0;
				render();
			}
		}

		function setZoom( value ) {
			zoom = Math.min( 4, Math.max( 1, value ) );
			render();
		}

		prev.addEventListener( 'click', function () {
			go( -1 );
		} );
		next.addEventListener( 'click', function () {
			go( 1 );
		} );
		zoomOut.addEventListener( 'click', function () {
			setZoom( zoom - 0.5 );
		} );
		zoomIn.addEventListener( 'click', function () {
			setZoom( zoom + 0.5 );
		} );
		stage.addEventListener( 'keydown', function ( e ) {
			// When zoomed, the arrow keys scroll the page instead.
			if ( zoom === 1 && ( 'ArrowLeft' === e.key || 'ArrowRight' === e.key ) ) {
				e.preventDefault();
				go( 'ArrowLeft' === e.key ? -1 : 1 );
			}
		} );

		var width = stage.clientWidth;
		window.addEventListener( 'resize', function () {
			if ( doc && stage.clientWidth !== width ) {
				width = stage.clientWidth;
				render();
			}
		} );

		pdfjs.getDocument( {
			url: root.dataset.pdf,
			cMapUrl: config.base + 'cmaps/',
			cMapPacked: true,
			standardFontDataUrl: config.base + 'standard_fonts/',
			iccUrl: config.base + 'iccs/',
			wasmUrl: config.base + 'wasm/',
			isEvalSupported: false
		} ).promise.then( function ( loaded ) {
			doc = loaded;
			render();
		} ).catch( fail );
	}

	function start() {
		var readers = document.querySelectorAll( '.na-reader' );
		if ( ! readers.length ) {
			return;
		}
		import( config.base + 'pdf.min.js?ver=' + config.version ).then( function ( pdfjs ) {
			pdfjs.GlobalWorkerOptions.workerSrc = config.base + 'pdf.worker.min.js?ver=' + config.version;
			readers.forEach( function ( root ) {
				setup( root, pdfjs );
			} );
		} ).catch( function () {
			readers.forEach( function ( root ) {
				root.dataset.state = 'error';
				root.querySelector( '.na-status' ).textContent = config.error;
			} );
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );

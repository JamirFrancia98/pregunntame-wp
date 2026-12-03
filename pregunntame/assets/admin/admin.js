/**
 * Panel de PREGUNNTAME — bucle de escaneo por lotes.
 *
 * Sin jQuery, sin dependencias. El escaneo lo empuja el navegador porque
 * WP-Cron no se ejecuta con fiabilidad en tiendas de poco tráfico, y porque
 * así el comerciante ve una barra de progreso real en lugar de una falsa.
 *
 * Reintento con retroceso exponencial: en hosting compartido un lote puede
 * fallar por un pico puntual. Abandonar al primer error sería un soporte
 * garantizado.
 */
( function () {
	'use strict';

	var MAX_RETRIES = 3;

	function post( action, data ) {
		var body = new URLSearchParams();
		body.append( 'action', action );
		body.append( 'nonce', PGN.nonce );

		Object.keys( data || {} ).forEach( function ( key ) {
			body.append( key, data[ key ] );
		} );

		return fetch( PGN.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		} ).then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( 'HTTP ' + response.status );
			}
			return response.json();
		} ).then( function ( payload ) {
			if ( ! payload || ! payload.success ) {
				throw new Error( ( payload && payload.data && payload.data.message ) || 'unknown' );
			}
			return payload.data;
		} );
	}

	function el( id ) {
		return document.getElementById( id );
	}

	function showProgress() {
		var intro = el( 'pgn-intro' );
		if ( intro ) {
			intro.hidden = true;
		}
		el( 'pgn-progress' ).hidden = false;
	}

	function updateProgress( status ) {
		var pct = Math.max( 0, Math.min( 100, status.progress || 0 ) );
		el( 'pgn-bar-fill' ).style.width = pct + '%';

		el( 'pgn-progress-text' ).textContent = PGN.i18n.ofProducts
			.replace( '%1$s', ( status.processed || 0 ).toLocaleString() )
			.replace( '%2$s', ( status.total || 0 ).toLocaleString() );
	}

	function finish( status ) {
		el( 'pgn-progress-title' ).textContent = PGN.i18n.done;
		el( 'pgn-bar-fill' ).style.width = '100%';

		// Recargar para pintar el resumen con el mismo marcado que el
		// servidor: duplicar la plantilla en JS sería una fuente segura de
		// divergencias entre lo que se ve al terminar y lo que se ve al volver.
		window.setTimeout( function () {
			window.location.reload();
		}, 600 );
	}

	function runBatch( jobId, retries ) {
		post( 'pgn_audit_batch', { job_id: jobId } )
			.then( function ( status ) {
				updateProgress( status );

				if ( status.done ) {
					finish( status );
					return;
				}

				// Pequeña pausa entre lotes para no saturar el servidor del
				// comerciante mientras atiende a sus clientes reales.
				window.setTimeout( function () {
					runBatch( jobId, 0 );
				}, 250 );
			} )
			.catch( function () {
				if ( retries < MAX_RETRIES ) {
					window.setTimeout( function () {
						runBatch( jobId, retries + 1 );
					}, Math.pow( 2, retries ) * 1000 );
					return;
				}

				el( 'pgn-progress-title' ).textContent = PGN.i18n.error;

				var retry = document.createElement( 'button' );
				retry.type = 'button';
				retry.className = 'button';
				retry.textContent = PGN.i18n.retry;
				retry.addEventListener( 'click', function () {
					retry.remove();
					el( 'pgn-progress-title' ).textContent = PGN.i18n.scanning;
					runBatch( jobId, 0 );
				} );
				el( 'pgn-progress' ).appendChild( retry );
			} );
	}

	function start( full ) {
		showProgress();
		post( 'pgn_audit_start', { full: full ? '1' : '0' } )
			.then( function ( status ) {
				updateProgress( status );
				runBatch( status.job_id, 0 );
			} )
			.catch( function () {
				el( 'pgn-progress-title' ).textContent = PGN.i18n.error;
			} );
	}

	function renderProducts( container, products ) {
		if ( ! products.length ) {
			container.textContent = PGN.i18n.noProducts;
			return;
		}

		var list = document.createElement( 'ul' );
		list.className = 'pgn-product-list';

		products.forEach( function ( product ) {
			var item = document.createElement( 'li' );
			var link = document.createElement( 'a' );
			link.href = product.edit || product.view || '#';
			link.textContent = product.name || '#' + product.id;
			item.appendChild( link );
			list.appendChild( item );
		} );

		container.innerHTML = '';
		container.appendChild( list );
	}

	document.addEventListener( 'click', function ( event ) {
		var target = event.target;

		if ( target.id === 'pgn-start' ) {
			start( true );
			return;
		}

		if ( target.id === 'pgn-rescan' ) {
			start( true );
			return;
		}

		if ( target.id === 'pgn-resume' ) {
			showProgress();
			runBatch( parseInt( target.getAttribute( 'data-job' ), 10 ), 0 );
			return;
		}

		if ( target.classList.contains( 'pgn-show-products' ) ) {
			var gap = target.getAttribute( 'data-gap' );
			var row = document.querySelector( '[data-gap-row="' + gap + '"]' );
			if ( ! row ) {
				return;
			}

			if ( ! row.hidden ) {
				row.hidden = true;
				return;
			}

			var container = row.querySelector( '.pgn-products' );
			row.hidden = false;
			container.textContent = PGN.i18n.loading;

			post( 'pgn_gap_products', { gap_key: gap } )
				.then( function ( data ) {
					renderProducts( container, data.products || [] );
				} )
				.catch( function () {
					container.textContent = PGN.i18n.error;
				} );
		}
	} );
}() );

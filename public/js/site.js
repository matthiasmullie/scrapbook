( function () {
	'use strict';

	/*
	 * Toggle a collapsible panel (main nav, docs nav) from its button.
	 */
	function bindToggle( button ) {
		var panel = document.getElementById( button.getAttribute( 'aria-controls' ) );
		if ( !panel ) {
			return;
		}
		button.addEventListener( 'click', function () {
			var isOpen = button.getAttribute( 'aria-expanded' ) === 'true';
			button.setAttribute( 'aria-expanded', String( !isOpen ) );
			panel.classList.toggle( 'is-open', !isOpen );
		} );
	}

	document.querySelectorAll( '.nav-toggle, .docs-nav-toggle' ).forEach( bindToggle );

	/*
	 * Light/dark toggle. Until it is used, the system theme applies. The
	 * button always offers the opposite of the theme that is in effect.
	 */
	var themeToggle = document.querySelector( '.theme-toggle' );
	if ( themeToggle ) {
		var systemDarkQuery = window.matchMedia( '(prefers-color-scheme: dark)' );

		var getActiveTheme = function () {
			return document.documentElement.getAttribute( 'data-theme' ) ||
				( systemDarkQuery.matches ? 'dark' : 'light' );
		};

		var updateThemeToggle = function () {
			var isDark = getActiveTheme() === 'dark';
			themeToggle.querySelector( '.theme-toggle-to-dark' ).hidden = isDark;
			themeToggle.querySelector( '.theme-toggle-to-light' ).hidden = !isDark;
			document.querySelectorAll( 'meta[name=theme-color]' ).forEach( function ( meta ) {
				meta.setAttribute( 'content', isDark ? '#1a1917' : '#fbf8f3' );
			} );
		};

		themeToggle.addEventListener( 'click', function () {
			var newTheme = getActiveTheme() === 'dark' ? 'light' : 'dark';
			document.documentElement.setAttribute( 'data-theme', newTheme );
			try {
				localStorage.setItem( 'theme', newTheme );
			} catch ( e ) {}
			updateThemeToggle();
		} );

		systemDarkQuery.addEventListener( 'change', updateThemeToggle );
		themeToggle.hidden = false;
		updateThemeToggle();
	}

	/*
	 * Tabs: arrow keys move between tabs, as per the WAI-ARIA tabs pattern.
	 */
	document.querySelectorAll( '[data-tabs]' ).forEach( function ( container ) {
		var tabs = Array.prototype.slice.call( container.querySelectorAll( '[role=tab]' ) );

		function select( selectedTab ) {
			tabs.forEach( function ( tab ) {
				var isSelected = tab === selectedTab;
				tab.setAttribute( 'aria-selected', String( isSelected ) );
				tab.tabIndex = isSelected ? 0 : -1;
				document.getElementById( tab.getAttribute( 'aria-controls' ) ).hidden = !isSelected;
			} );
		}

		tabs.forEach( function ( tab, index ) {
			tab.addEventListener( 'click', function () {
				select( tab );
			} );
			tab.addEventListener( 'keydown', function ( event ) {
				var offset = { ArrowRight: 1, ArrowLeft: -1 }[ event.key ];
				if ( offset ) {
					var nextTab = tabs[ ( index + offset + tabs.length ) % tabs.length ];
					select( nextTab );
					nextTab.focus();
				}
			} );
		} );
	} );

	/*
	 * Copy buttons on code blocks.
	 */
	var copyIcon = '<svg class="icon" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>',
		checkIcon = '<svg class="icon" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>';

	function addCopyButton( container, getText ) {
		if ( !navigator.clipboard ) {
			return;
		}
		var button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'copy-button';
		button.setAttribute( 'aria-label', 'Copy to clipboard' );
		button.innerHTML = copyIcon;
		button.addEventListener( 'click', function () {
			navigator.clipboard.writeText( getText().trim() ).then( function () {
				button.innerHTML = checkIcon;
				button.classList.add( 'is-copied' );
				setTimeout( function () {
					button.innerHTML = copyIcon;
					button.classList.remove( 'is-copied' );
				}, 1500 );
			} );
		} );
		container.classList.add( 'has-copy' );
		container.appendChild( button );
	}

	document.querySelectorAll( 'pre' ).forEach( function ( pre ) {
		if ( pre.closest( '.hero-demo, .layers-code' ) ) {
			return;
		}
		addCopyButton( pre.parentNode, function () {
			return pre.textContent;
		} );
	} );

	document.querySelectorAll( '.install-box' ).forEach( function ( box ) {
		addCopyButton( box, function () {
			return box.querySelector( 'code' ).textContent;
		} );
	} );

	/*
	 * API reference: the versions index of docs.scrapbook.cash, in an iframe.
	 * That page (see api-reference.js) reports its height, and follows the
	 * theme that this page passes on.
	 */
	var apiReferenceFrame = document.querySelector( '.api-reference-frame' );
	if ( apiReferenceFrame ) {
		var apiReferenceOrigin = new URL( apiReferenceFrame.src ).origin;

		var sendThemeToFrame = function () {
			apiReferenceFrame.contentWindow.postMessage( {
				type: 'scrapbook-theme',
				// No theme means: follow the system theme.
				theme: document.documentElement.getAttribute( 'data-theme' ) || ''
			}, apiReferenceOrigin );
		};

		window.addEventListener( 'message', function ( event ) {
			if (
				event.origin === apiReferenceOrigin &&
				event.source === apiReferenceFrame.contentWindow &&
				event.data && event.data.type === 'scrapbook-api-height' &&
				typeof event.data.height === 'number' && event.data.height > 0
			) {
				apiReferenceFrame.style.height = event.data.height + 'px';
			}
		} );

		apiReferenceFrame.addEventListener( 'load', sendThemeToFrame );
		new MutationObserver( sendThemeToFrame ).observe( document.documentElement, {
			attributes: true,
			attributeFilter: [ 'data-theme' ]
		} );
	}

	/*
	 * Docs: list the methods of the current page in the sidebar, below the
	 * link to that page, and mark the method that is being read. Pages
	 * without methods (e.g. Contributing) list their sections instead.
	 */
	var docsNav = document.getElementById( 'docs-nav' ),
		currentNavLink = docsNav && docsNav.querySelector( 'a[aria-current="page"]' ),
		methodHeadings = Array.prototype.slice.call( document.querySelectorAll( '.prose .method-name[id]' ) ),
		isMethodList = methodHeadings.length > 0,
		navHeadings = isMethodList ?
			methodHeadings :
			Array.prototype.slice.call( document.querySelectorAll( '.docs-body > h2[id], .docs-body > h3[id]' ) );

	if ( currentNavLink && navHeadings.length ) {
		var methodList = document.createElement( 'ul' ),
			methodLinks = [],
			activeMethodIndex = -1;

		// Pages with methods in more than one section (e.g. PSR-6 Pool and
		// Item) get a label per section.
		var findSectionTitle = function ( heading ) {
			for ( var element = heading.previousElementSibling; element; element = element.previousElementSibling ) {
				if ( element.tagName === 'H2' ) {
					return element;
				}
			}
			return null;
		};
		var sectionTitles = navHeadings.map( findSectionTitle ),
			hasMultipleSections = isMethodList && sectionTitles.some( function ( title ) {
				return title !== sectionTitles[ 0 ];
			} );

		methodList.className = isMethodList ? 'docs-nav-methods' : 'docs-nav-methods docs-nav-sections';
		navHeadings.forEach( function ( heading, index ) {
			if ( hasMultipleSections && sectionTitles[ index ] && sectionTitles[ index ] !== sectionTitles[ index - 1 ] ) {
				var label = document.createElement( 'li' );
				label.className = 'docs-nav-methods-label';
				label.textContent = sectionTitles[ index ].textContent;
				methodList.appendChild( label );
			}

			var nameElement = heading.querySelector( '.signature-name' ),
				item = document.createElement( 'li' ),
				link = document.createElement( 'a' );
			link.href = '#' + heading.id;
			if ( isMethodList ) {
				link.textContent = nameElement ? nameElement.textContent : heading.textContent.split( '(' )[ 0 ];
			} else {
				link.textContent = heading.textContent;
				if ( heading.tagName === 'H3' ) {
					item.className = 'docs-nav-subsection';
				}
			}
			item.appendChild( link );
			methodList.appendChild( item );
			methodLinks.push( link );
		} );
		currentNavLink.parentNode.appendChild( methodList );

		// On small screens, close the docs nav after jumping to a method or section.
		var docsNavToggle = document.querySelector( '.docs-nav-toggle' );
		methodList.addEventListener( 'click', function ( event ) {
			if ( event.target.tagName === 'A' && docsNavToggle && docsNavToggle.getAttribute( 'aria-expanded' ) === 'true' ) {
				docsNavToggle.click();
			}
		} );

		// Keep the active link in view when the sidebar itself scrolls.
		var revealInNav = function ( link ) {
			if ( docsNav.scrollHeight <= docsNav.clientHeight ) {
				return;
			}
			var linkTop = link.offsetTop,
				linkBottom = linkTop + link.offsetHeight;
			if ( linkTop < docsNav.scrollTop ) {
				docsNav.scrollTop = linkTop - 24;
			} else if ( linkBottom > docsNav.scrollTop + docsNav.clientHeight ) {
				docsNav.scrollTop = linkBottom - docsNav.clientHeight + 24;
			}
		};

		var updateActiveMethod = function () {
			// A method is "being read" once its heading is near the top of
			// the screen, below the sticky header.
			var activationOffset = 120,
				newIndex = -1;
			navHeadings.forEach( function ( heading, index ) {
				if ( heading.getBoundingClientRect().top <= activationOffset ) {
					newIndex = index;
				}
			} );
			if ( newIndex === activeMethodIndex ) {
				return;
			}
			activeMethodIndex = newIndex;
			methodLinks.forEach( function ( link, index ) {
				var isActive = index === newIndex;
				link.classList.toggle( 'is-active', isActive );
				if ( isActive ) {
					link.setAttribute( 'aria-current', 'location' );
					revealInNav( link );
				} else {
					link.removeAttribute( 'aria-current' );
				}
			} );
		};

		var isUpdateScheduled = false;
		window.addEventListener( 'scroll', function () {
			if ( !isUpdateScheduled ) {
				isUpdateScheduled = true;
				window.requestAnimationFrame( function () {
					isUpdateScheduled = false;
					updateActiveMethod();
				} );
			}
		}, { passive: true } );
		updateActiveMethod();
	}

	/*
	 * Anchor links on docs headings.
	 */
	document.querySelectorAll( '.prose h2[id], .prose h3[id]' ).forEach( function ( heading ) {
		var anchor = document.createElement( 'a' );
		anchor.className = 'heading-anchor';
		anchor.href = '#' + heading.id;
		anchor.setAttribute( 'aria-label', 'Link to this section' );
		anchor.textContent = '#';
		heading.appendChild( anchor );
	} );

	/*
	 * Home page: highlight the matching layer when hovering a line of code,
	 * and the other way around.
	 */
	var layerElements = document.querySelectorAll( '.section-layers [data-layer]' );
	layerElements.forEach( function ( element ) {
		function setActive( isActive ) {
			var layerName = element.getAttribute( 'data-layer' );
			layerElements.forEach( function ( other ) {
				other.classList.toggle( 'is-active', isActive && other.getAttribute( 'data-layer' ) === layerName );
			} );
		}
		element.addEventListener( 'mouseover', function ( event ) {
			event.stopPropagation();
			setActive( true );
		} );
		element.addEventListener( 'mouseleave', function () {
			setActive( false );
		} );
	} );

	/*
	 * Home page: "Build your cache".
	 */
	var builder = document.querySelector( '.builder' );
	if ( !builder ) {
		return;
	}

	var adapters = {
		memcached: {
			src: "// create \\Memcached object pointing to your Memcached server\n" +
				"$client = new \\Memcached();\n" +
				"$client->addServer('localhost', 11211);\n" +
				"// create Scrapbook cache object\n" +
				"$cache = new \\MatthiasMullie\\Scrapbook\\Adapters\\Memcached($client);\n",
			install: [ 'pie install php-memcached/php-memcached' ]
		},
		redis: {
			src: "// create \\Redis object pointing to your Redis server\n" +
				"$client = new \\Redis();\n" +
				"$client->connect('127.0.0.1');\n" +
				"// create Scrapbook cache object\n" +
				"$cache = new \\MatthiasMullie\\Scrapbook\\Adapters\\Redis($client);\n",
			install: [ 'pie install phpredis/phpredis' ]
		},
		couchbase: {
			src: "// create \\Couchbase\\Bucket object pointing to your Couchbase server\n" +
				"$options = new \\Couchbase\\ClusterOptions();\n" +
				"$options->credentials('username', 'password');\n" +
				"$cluster = new \\Couchbase\\Cluster('couchbase://localhost', $options);\n" +
				"$bucket = $cluster->bucket('default');\n" +
				"$collection = $bucket->defaultCollection();\n" +
				"$bucketManager = $cluster->buckets();\n" +
				"// create Scrapbook cache object\n" +
				"$cache = new \\MatthiasMullie\\Scrapbook\\Adapters\\Couchbase($collection, $bucketManager, $bucket);\n",
			install: [ 'pecl install couchbase', 'composer require couchbase/couchbase' ]
		},
		apc: {
			src: "// create Scrapbook cache object\n" +
				"$cache = new \\MatthiasMullie\\Scrapbook\\Adapters\\Apc();\n",
			install: [ 'pie install apcu/apcu' ]
		},
		mysql: {
			src: "// create \\PDO object pointing to your MySQL server\n" +
				"$client = new \\PDO('mysql:dbname=cache;host=127.0.0.1', 'root', '');\n" +
				"// create Scrapbook cache object\n" +
				"$cache = new \\MatthiasMullie\\Scrapbook\\Adapters\\MySQL($client);\n",
			install: []
		},
		sqlite: {
			src: "// create \\PDO object pointing to your SQLite database\n" +
				"$client = new \\PDO('sqlite:cache.db');\n" +
				"// create Scrapbook cache object\n" +
				"$cache = new \\MatthiasMullie\\Scrapbook\\Adapters\\SQLite($client);\n",
			install: []
		},
		pgsql: {
			src: "// create \\PDO object pointing to your PostgreSQL database\n" +
				"$client = new \\PDO('pgsql:user=postgres dbname=cache password=');\n" +
				"// create Scrapbook cache object\n" +
				"$cache = new \\MatthiasMullie\\Scrapbook\\Adapters\\PostgreSQL($client);\n",
			install: []
		},
		flysystem: {
			src: "// create Flysystem object\n" +
				"$adapter = new \\League\\Flysystem\\Local\\LocalFilesystemAdapter('/path/to/cache', null, LOCK_EX);\n" +
				"$filesystem = new \\League\\Flysystem\\Filesystem($adapter);\n" +
				"// create Scrapbook cache object\n" +
				"$cache = new \\MatthiasMullie\\Scrapbook\\Adapters\\Flysystem($filesystem);\n",
			install: [ 'composer require league/flysystem' ]
		},
		memory: {
			src: "// create Scrapbook cache object\n" +
				"$cache = new \\MatthiasMullie\\Scrapbook\\Adapters\\MemoryStore();\n",
			install: []
		}
	};

	var types = {
		keyvaluestore: "// set a value\n" +
			"$cache->set('key', 'value'); // returns true\n" +
			"\n" +
			"// get a value\n" +
			"$cache->get('key'); // returns 'value'\n",
		psr6: "// create Pool object from cache engine\n" +
			"$pool = new \\MatthiasMullie\\Scrapbook\\Psr6\\Pool($cache);\n" +
			"\n" +
			"// get item from Pool\n" +
			"$item = $pool->getItem('key');\n" +
			"\n" +
			"// get item value\n" +
			"$value = $item->get();\n" +
			"\n" +
			"// ... or change the value & store it to cache\n" +
			"$item->set('updated-value');\n" +
			"$pool->save($item);\n",
		psr16: "// create SimpleCache object from cache engine\n" +
			"$simplecache = new \\MatthiasMullie\\Scrapbook\\Psr16\\SimpleCache($cache);\n" +
			"\n" +
			"// get value from cache\n" +
			"$value = $simplecache->get('key');\n" +
			"\n" +
			"// ... or store a new value to cache\n" +
			"$simplecache->set('key', 'updated-value');\n"
	};

	var extras = {
		buffered: {
			begin: "// create buffered cache layer over our real cache\n" +
				"$cache = new \\MatthiasMullie\\Scrapbook\\Buffered\\BufferedStore($cache);\n",
			end: ''
		},
		transactional: {
			begin: "// create transactional cache layer over our real cache\n" +
				"$cache = new \\MatthiasMullie\\Scrapbook\\Buffered\\TransactionalStore($cache);\n" +
				"\n" +
				"// begin a transaction\n" +
				"$cache->begin();\n",
			end: "// now commit all write operations\n" +
				"$cache->commit();\n"
		},
		stalewhilerevalidate: {
			begin: "// create stale-while-revalidate stampede protection layer over our real cache\n" +
				"$cache = new \\MatthiasMullie\\Scrapbook\\Scale\\StampedeProtector\\StaleWhileRevalidate($cache);\n",
			end: ''
		},
		requestcoalescing: {
			begin: "// create request coalescing stampede protection layer over our real cache\n" +
				"$cache = new \\MatthiasMullie\\Scrapbook\\Scale\\StampedeProtector\\RequestCoalescing($cache);\n",
			end: ''
		},
		shard: {
			begin: "// create a second cache server\n" +
				"// (MemoryStore for this example, but could be anything)\n" +
				"$cache2 = new \\MatthiasMullie\\Scrapbook\\Adapters\\MemoryStore();\n" +
				"\n" +
				"// create shard layer over our real caches\n" +
				"// all data will now automatically be distributed between both caches\n" +
				"$cache = new \\MatthiasMullie\\Scrapbook\\Scale\\Shard($cache, $cache2);\n",
			end: ''
		}
	};

	var escapeHtml = function ( text ) {
		return text.replace( /&/g, '&amp;' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' );
	};

	/*
	 * Minimal PHP highlighter for the generated code. It emits the same
	 * classes as Rouge, so the code looks the same as elsewhere on the site.
	 */
	var highlightPhp = function ( source ) {
		var tokenPattern = /(\/\/[^\n]*)|('(?:[^'\\]|\\.)*')|(\$[A-Za-z_]\w*)|\b(new|null|true|false)\b|(\\?[A-Z][A-Za-z0-9_]*(?:\\[A-Za-z0-9_]+)*)|(\b\d+\b)|(->)([A-Za-z_]\w*)/g,
			output = '',
			lastIndex = 0,
			match;

		function wrap( className, text ) {
			return '<span class="' + className + '">' + escapeHtml( text ) + '</span>';
		}

		while ( ( match = tokenPattern.exec( source ) ) !== null ) {
			output += escapeHtml( source.slice( lastIndex, match.index ) );
			if ( match[ 1 ] ) {
				output += wrap( 'c1', match[ 1 ] );
			} else if ( match[ 2 ] ) {
				output += wrap( 's1', match[ 2 ] );
			} else if ( match[ 3 ] ) {
				output += wrap( 'nv', match[ 3 ] );
			} else if ( match[ 4 ] ) {
				output += wrap( 'k', match[ 4 ] );
			} else if ( match[ 5 ] ) {
				output += wrap( 'nc', match[ 5 ] );
			} else if ( match[ 6 ] ) {
				output += wrap( 'mi', match[ 6 ] );
			} else {
				output += wrap( 'o', match[ 7 ] ) + wrap( 'nf', match[ 8 ] );
			}
			lastIndex = tokenPattern.lastIndex;
		}
		return output + escapeHtml( source.slice( lastIndex ) );
	};

	var installOutput = document.getElementById( 'builder-install' ),
		sourceOutput = builder.querySelector( '.code-window:last-child code' );

	function generateCode() {
		var adapter = adapters[ builder.querySelector( '[name=adapter]:checked' ).value ],
			type = types[ builder.querySelector( '[name=type]:checked' ).value ],
			selectedExtras = Array.prototype.map.call(
				builder.querySelectorAll( '[name=extra]:checked' ),
				function ( input ) {
					return extras[ input.value ];
				}
			),
			install = [ 'composer require matthiasmullie/scrapbook' ].concat( adapter.install ),
			source = adapter.src + '\n';

		selectedExtras.forEach( function ( extra ) {
			source += extra.begin + '\n';
		} );
		source += type + '\n';
		selectedExtras.forEach( function ( extra ) {
			if ( extra.end ) {
				source += extra.end + '\n';
			}
		} );

		installOutput.textContent = install.join( '\n' );
		sourceOutput.innerHTML = highlightPhp( source.trim() );
	}

	builder.addEventListener( 'change', generateCode );
	generateCode();
}() );

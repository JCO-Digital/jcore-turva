import { useState, useEffect, useMemo } from '@wordpress/element';
import { Spinner } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import DirectiveCard from './DirectiveCard';
import AddDirectivePanel from './AddDirectivePanel';
import { FLAG_DIRECTIVES } from '../constants';

export default function DirectivesManager( {
	headerType,
	availableDirectives,
	sourcePlaceholder,
} ) {
	const [ sources, setSources ] = useState( null );
	const [ error, setError ] = useState( null );
	// { directive, message } of the last source that could not be saved.
	const [ saveError, setSaveError ] = useState( null );

	const reportSaveError = ( directive, e ) =>
		setSaveError( {
			directive,
			message:
				e?.message ||
				__( 'Failed to add source. Please try again.', 'jcore-turva' ),
		} );

	useEffect( () => {
		apiFetch( {
			path: addQueryArgs( '/jcore-turva/v1/sources', {
				header_type: headerType,
			} ),
		} )
			.then( setSources )
			.catch( () =>
				setError( __( 'Failed to load directives.', 'jcore-turva' ) )
			);
	}, [ headerType ] );

	const grouped = useMemo( () => {
		if ( ! sources ) {
			return {};
		}
		return sources.reduce( ( acc, source ) => {
			if ( ! acc[ source.directive ] ) {
				acc[ source.directive ] = [];
			}
			acc[ source.directive ].push( source );
			return acc;
		}, {} );
	}, [ sources ] );

	const usedDirectives = Object.keys( grouped );

	const handleAddSource = async ( directive, value ) => {
		setSaveError( null );
		try {
			const newSource = await apiFetch( {
				path: '/jcore-turva/v1/sources',
				method: 'POST',
				data: {
					header_type: headerType,
					directive,
					source: value,
					enabled: true,
				},
			} );
			setSources( ( prev ) => [
				// The server drops the empty "denied" source once an origin is allowed.
				...prev.filter(
					( s ) =>
						headerType !== 'permissions' ||
						s.directive !== directive ||
						s.source !== ''
				),
				newSource,
			] );
			return true;
		} catch ( e ) {
			reportSaveError( directive, e );
			return false;
		}
	};

	const handleToggleSource = async ( id, enabled ) => {
		// Optimistic update.
		setSources( ( prev ) =>
			prev.map( ( s ) => ( s.id === id ? { ...s, enabled } : s ) )
		);
		try {
			await apiFetch( {
				path: `/jcore-turva/v1/sources/${ id }`,
				method: 'PUT',
				data: { enabled },
			} );
		} catch {
			// Revert on failure.
			setSources( ( prev ) =>
				prev.map( ( s ) =>
					s.id === id ? { ...s, enabled: ! enabled } : s
				)
			);
		}
	};

	const handleEditSource = async ( id, value ) => {
		const { source: previous, directive } = sources.find(
			( s ) => s.id === id
		);
		setSaveError( null );
		setSources( ( prev ) =>
			prev.map( ( s ) => ( s.id === id ? { ...s, source: value } : s ) )
		);
		try {
			const updated = await apiFetch( {
				path: `/jcore-turva/v1/sources/${ id }`,
				method: 'PUT',
				data: { source: value },
			} );
			// The server may have normalized the value.
			setSources( ( prev ) =>
				prev.map( ( s ) => ( s.id === id ? updated : s ) )
			);
		} catch ( e ) {
			reportSaveError( directive, e );
			setSources( ( prev ) =>
				prev.map( ( s ) =>
					s.id === id ? { ...s, source: previous } : s
				)
			);
		}
	};

	const handleDeleteSource = async ( id ) => {
		const backup = sources;
		setSources( ( prev ) => prev.filter( ( s ) => s.id !== id ) );
		try {
			await apiFetch( {
				path: `/jcore-turva/v1/sources/${ id }`,
				method: 'DELETE',
			} );
		} catch {
			setSources( backup );
		}
	};

	const handleDeleteDirective = async ( directive ) => {
		const toDelete = sources.filter( ( s ) => s.directive === directive );
		const backup = sources;
		setSources( ( prev ) =>
			prev.filter( ( s ) => s.directive !== directive )
		);
		try {
			await Promise.all(
				toDelete.map( ( s ) =>
					apiFetch( {
						path: `/jcore-turva/v1/sources/${ s.id }`,
						method: 'DELETE',
					} )
				)
			);
		} catch {
			setSources( backup );
		}
	};

	const handleBlockDirective = async ( directive ) => {
		const toDelete = sources.filter( ( s ) => s.directive === directive );
		setSaveError( null );
		try {
			// An empty source renders as `feature=()`. Create it before removing the
			// others so the directive never drops out of the header.
			const blocked = await apiFetch( {
				path: '/jcore-turva/v1/sources',
				method: 'POST',
				data: {
					header_type: headerType,
					directive,
					source: '',
					enabled: true,
				},
			} );
			setSources( ( prev ) => [ ...prev, blocked ] );

			const ids = toDelete.map( ( s ) => s.id );
			await apiFetch( {
				path: '/jcore-turva/v1/sources',
				method: 'DELETE',
				data: { ids },
			} );
			setSources( ( prev ) =>
				prev.filter( ( s ) => ! ids.includes( s.id ) )
			);
		} catch ( e ) {
			reportSaveError( directive, e );
		}
	};

	const handleAddDirective = async ( directive ) => {
		// Flag directives use a placeholder source value; the PHP builder ignores it.
		if ( FLAG_DIRECTIVES.includes( directive ) ) {
			await handleAddSource( directive, '1' );
			return;
		}

		// Permissions-Policy has no fallback directive and takes `self` unquoted.
		if ( headerType === 'permissions' ) {
			await handleAddSource( directive, 'self' );
			return;
		}

		// Seed the new directive with the enabled default-src sources so it starts
		// no more restrictive than the fallback. If default-src has no sources yet,
		// fall back to 'self'.
		const defaultSrcSources = sources
			.filter( ( s ) => s.directive === 'default-src' && s.enabled )
			.map( ( s ) => s.source );

		const seedValues =
			defaultSrcSources.length > 0 ? defaultSrcSources : [ "'self'" ];

		try {
			const newSources = await Promise.all(
				seedValues.map( ( value ) =>
					apiFetch( {
						path: '/jcore-turva/v1/sources',
						method: 'POST',
						data: {
							header_type: headerType,
							directive,
							source: value,
							enabled: true,
						},
					} )
				)
			);
			setSources( ( prev ) => [ ...prev, ...newSources ] );
		} catch {
			// Directive card will not appear; user can retry.
		}
	};

	if ( error ) {
		return <p className="jcore-turva__error">{ error }</p>;
	}

	if ( sources === null ) {
		return <Spinner />;
	}

	return (
		<div className="jcore-turva__directives">
			{ Object.entries( grouped ).map(
				( [ directive, directiveSources ] ) => (
					<DirectiveCard
						key={ directive }
						directive={ directive }
						sources={ directiveSources }
						sourcePlaceholder={ sourcePlaceholder }
						error={
							saveError?.directive === directive
								? saveError.message
								: null
						}
						showMatchType={ headerType === 'csp' }
						onAddSource={ handleAddSource }
						onToggleSource={ handleToggleSource }
						onEditSource={ handleEditSource }
						onDeleteSource={ handleDeleteSource }
						onDeleteDirective={ handleDeleteDirective }
						onBlockDirective={
							headerType === 'permissions'
								? handleBlockDirective
								: undefined
						}
					/>
				)
			) }
			{ saveError && ! grouped[ saveError.directive ] && (
				<p className="jcore-turva__error" role="alert">
					{ saveError.message }
				</p>
			) }
			<AddDirectivePanel
				availableDirectives={ availableDirectives }
				usedDirectives={ usedDirectives }
				onAdd={ handleAddDirective }
			/>
		</div>
	);
}

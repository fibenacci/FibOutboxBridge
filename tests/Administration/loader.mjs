// Templates and styles are irrelevant to the logic under test; component sources are ES modules.
const ASSET = /\.(twig|scss)$/;
const SOURCE = /\/src\/Resources\/app\/administration\/.*\.js$/;

export async function load(url, context, nextLoad) {
    if (ASSET.test(url)) {
        return { format: 'module', source: 'export default "";', shortCircuit: true };
    }

    if (SOURCE.test(url)) {
        return nextLoad(url, { ...context, format: 'module' });
    }

    return nextLoad(url, context);
}

/** The administration's bundler resolves `./file` to `./file.js`; Node does not. */
export async function resolve(specifier, context, nextResolve) {
    try {
        return await nextResolve(specifier, context);
    } catch (error) {
        if (error.code !== 'ERR_MODULE_NOT_FOUND' || !specifier.startsWith('.')) {
            throw error;
        }

        return nextResolve(`${specifier}.js`, context);
    }
}

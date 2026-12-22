/**
 * window.phpdot.route(name, params, query): the address of an exposed route, built in the page as url() builds it on
 * the server. A host parameter takes the value given, else the page's own host's; a path parameter takes the value
 * given; a missing one throws, naming the route and the parameter.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */
window.phpdot.route = function (name, params, query) {
    var url = window.phpdot.routes[name];
    var label = /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/;

    if (url === undefined) {
        throw new Error("Route '" + name + "' is not in the catalog: expose it.");
    }

    params = params || {};

    var parts = /^(https?:\/\/)([^\/]*)(.*)$/.exec(url);
    var origin = '';
    var path = url;

    if (parts !== null) {
        var host = parts[2];
        var names = [];
        var shape = host.split(/(\{\w+\})/).map(function (piece) {
            var named = /^\{(\w+)\}$/.exec(piece);

            if (named !== null) {
                names.push(named[1]);

                return '([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)';
            }

            return piece.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        }).join('');
        var own = new RegExp('^' + shape + '$').exec(window.location.host.toLowerCase());
        var mine = {};

        names.forEach(function (key, at) {
            if (own !== null) {
                mine[key] = own[at + 1];
            }
        });

        origin = parts[1] + host.replace(/\{(\w+)\}/g, function (whole, key) {
            var value = params[key] !== undefined ? String(params[key]) : mine[key];

            if (value === undefined) {
                throw new Error("Route '" + name + "' needs the host parameter '" + key + "' and none was given or matched.");
            }

            if (!label.test(value)) {
                throw new Error("Host parameter '" + key + "' of route '" + name + "' is one lower-case label: the value given is not.");
            }

            return value;
        });
        path = parts[3];
    }

    path = path.replace(/\/\{(\w+)\?\}/g, function (whole, key) {
        return params[key] === undefined ? '' : '/' + encodeURIComponent(String(params[key]));
    }).replace(/\{(\w+)\}/g, function (whole, key) {
        if (params[key] === undefined) {
            throw new Error("Route '" + name + "' needs the parameter '" + key + "'.");
        }

        return encodeURIComponent(String(params[key]));
    });

    var search = query ? new URLSearchParams(query).toString() : '';

    return origin + path + (search === '' ? '' : '?' + search);
};

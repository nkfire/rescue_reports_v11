(function () {
    'use strict';

    function initDetailMap(el) {

        var lat = parseFloat(el.getAttribute('data-lat'));
        var lon = parseFloat(el.getAttribute('data-lon'));
        var title = el.getAttribute('data-title') || '';
        if (!Number.isFinite(lat) || !Number.isFinite(lon)) return;

        var map = L.map(el).setView([lat, lon], 14);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>-Mitwirkende',
            maxZoom: 19
        }).addTo(map);
        L.marker([lat, lon]).addTo(map).bindPopup(Object.assign(document.createElement("span"), {textContent: title})).openPopup();
    }

    function initListMap(el) {

        var zoom = parseInt(el.getAttribute('data-zoom') || '11', 10);

        var map = L.map(el).setView([51.163375, 10.447683], zoom);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>-Mitwirkende',
            maxZoom: 19
        }).addTo(map);

        var spans = el.querySelectorAll('.rr-map-event');
        var markers = [];

        spans.forEach(function (span) {
            var lat = parseFloat(span.getAttribute('data-lat'));
            var lon = parseFloat(span.getAttribute('data-lon'));
            var t   = span.getAttribute('data-title') || '';
            var url = span.getAttribute('data-url') || '';
            if (!Number.isFinite(lat) || !Number.isFinite(lon)) return;

            var popup = document.createElement('div');
            var heading = document.createElement('strong');
            heading.textContent = t;
            popup.append(heading);
            if (url) {
                var link = document.createElement('a');
                link.href = url;
                link.textContent = 'Details ansehen';
                popup.append(document.createElement('br'), link);
            }

            var marker = L.marker([lat, lon]).bindPopup(popup);
            marker.addTo(map);
            markers.push(marker);
        });

        if (markers.length === 1) {
            map.setView(markers[0].getLatLng(), zoom);
        } else if (markers.length > 1) {
            var group = L.featureGroup(markers);
            map.fitBounds(group.getBounds().pad(0.15));
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        if (typeof L === 'undefined') return;
        document.querySelectorAll('[data-rr-detail-map]').forEach(initDetailMap);
        document.querySelectorAll('[data-rr-list-map]').forEach(initListMap);
    });
})();

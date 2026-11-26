/* =====================================
   CampusSphere - Events Page JavaScript
===================================== */

const eventSearch = document.getElementById("eventSearch");
const categoryFilter = document.getElementById("categoryFilter");
const sortEvents = document.getElementById("sortEvents");
const eventsGrid = document.getElementById("eventsGrid");
const eventsCount = document.getElementById("eventsCount");
const noEvents = document.getElementById("noEvents");

if (
    eventSearch &&
    categoryFilter &&
    sortEvents &&
    eventsGrid &&
    eventsCount &&
    noEvents
) {
    const eventCards = Array.from(
        eventsGrid.querySelectorAll(".explore-card")
    );

    function filterAndSortEvents() {
        const searchText = eventSearch.value.trim().toLowerCase();
        const selectedCategory = categoryFilter.value;
        const selectedSort = sortEvents.value;

        let visibleCards = [];

        eventCards.forEach(function (card) {
            const eventName = card.dataset.name.toLowerCase();
            const eventCategory = card.dataset.category.toLowerCase();
            const eventText = card.textContent.toLowerCase();

            const matchesSearch = eventText.includes(searchText);
            const matchesCategory =
                selectedCategory === "all" ||
                eventCategory === selectedCategory;

            const shouldShow = matchesSearch && matchesCategory;

            card.hidden = !shouldShow;

            if (shouldShow) {
                visibleCards.push(card);
            }
        });

        if (selectedSort === "name") {
            visibleCards.sort(function (a, b) {
                return a.dataset.name.localeCompare(b.dataset.name);
            });

            visibleCards.forEach(function (card) {
                eventsGrid.appendChild(card);
            });
        } else {
            eventCards.forEach(function (card) {
                eventsGrid.appendChild(card);
            });
        }

        eventsCount.textContent =
            "Showing " + visibleCards.length +
            (visibleCards.length === 1 ? " event" : " events");

        noEvents.style.display =
            visibleCards.length === 0 ? "block" : "none";
    }

    eventSearch.addEventListener("input", filterAndSortEvents);
    categoryFilter.addEventListener("change", filterAndSortEvents);
    sortEvents.addEventListener("change", filterAndSortEvents);

    // Support category links such as events.html?category=sports

    const urlParams = new URLSearchParams(window.location.search);
    const requestedCategory = urlParams.get("category");

    if (
        requestedCategory &&
        Array.from(categoryFilter.options).some(function (option) {
            return option.value === requestedCategory.toLowerCase();
        })
    ) {
        categoryFilter.value = requestedCategory.toLowerCase();
    }

    filterAndSortEvents();
}
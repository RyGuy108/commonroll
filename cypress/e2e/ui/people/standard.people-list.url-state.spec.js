/// <reference types="cypress" />

const tomSelectItems = (selector) => cy.get(selector).siblings(".ts-wrapper").find(".ts-control .item");

// The active-filter count is filled in once the list has applied its filters and started tracking its view.
const waitForList = () => {
    cy.get("#members tbody tr", { timeout: 10000 }).should("have.length.greaterThan", 0);
    cy.get("#people-filter-count [data-count]", { timeout: 10000 }).invoke("text").should("match", /^\d+$/);
};

const visitPeopleList = (query = "") => {
    cy.visit(`/people/list${query}`);
    waitForList();
    cy.openPeopleFilters();
};

const columnIndex = (win, title) =>
    win
        .$("#members")
        .DataTable()
        .columns()
        .header()
        .toArray()
        .findIndex((th) => th.textContent.trim() === title);

describe("People list keeps its view in the address bar", () => {
    beforeEach(() => {
        cy.setupStandardSession();
    });

    it("restores a chosen filter after a reload", () => {
        visitPeopleList();
        cy.tomSelectByText(".filter-Classification", "Member");
        cy.location("search").should("include", "f-Classification=");

        cy.reload();
        waitForList();
        tomSelectItems(".filter-Classification").should("have.length", 1).and("contain", "Member");
        cy.window().then((win) => {
            const index = columnIndex(win, "Classification");
            const shown = win
                .$("#members")
                .DataTable()
                .column(index, { search: "applied" })
                .data()
                .toArray()
                .map((cell) => win.$("<div>").html(cell).text().trim());
            expect(shown.length).to.be.greaterThan(0);
            expect(shown.every((name) => name === "Member")).to.equal(true);
        });
    });

    it("remembers that a default filter was cleared", () => {
        visitPeopleList();
        tomSelectItems(".filter-DeceasedStatus").should("contain", "Living");
        cy.window().then((win) => win.document.getElementById("filter-deceased").tomselect.clear());
        cy.location("search").should("include", "f-DeceasedStatus=");

        cy.reload();
        waitForList();
        tomSelectItems(".filter-DeceasedStatus").should("not.exist");
    });

    it("restores the sort order and page", () => {
        visitPeopleList();
        cy.window().then((win) => {
            const table = win.$("#members").DataTable();
            table.order([[columnIndex(win, "Name"), "desc"]]).draw();
            table.page(1).draw(false);
        });
        cy.location("search").should("include", "sort=").and("include", "page=2");

        cy.reload();
        waitForList();
        cy.window().then((win) => {
            const table = win.$("#members").DataTable();
            expect(table.order()[0]).to.deep.equal([columnIndex(win, "Name"), "desc"]);
            expect(table.page()).to.equal(1);
        });
    });

    it("leaves the address bar alone until the view changes", () => {
        visitPeopleList();
        cy.location("search").should("equal", "");
    });
});

describe("People list controls are named", () => {
    beforeEach(() => {
        cy.setupStandardSession();
        visitPeopleList();
    });

    it("labels every filter by its visible label", () => {
        cy.get("#people-filters .ts-control input").each(($input) => {
            const labelId = $input.attr("aria-labelledby");
            expect(labelId, $input.attr("id")).to.be.a("string").and.not.be.empty;
            cy.get(`#${labelId}`).invoke("text").should("not.be.empty");
        });
    });

    it("names each row's action menu after the person", () => {
        cy.get("#members tbody tr")
            .first()
            .find("[data-bs-toggle=dropdown]")
            .should("have.attr", "aria-label")
            .and("match", /^Actions for \S/);
    });

    it("does not link people without a family to a missing family page", () => {
        cy.get('#members a[href$="/people/family/0"]').should("not.exist");
    });
});

describe("People list header action", () => {
    it("offers Add New Person to someone who can add records", () => {
        cy.setupAdminSession();
        visitPeopleList();
        cy.get(".page-header a.btn").contains("Add New Person").should("have.attr", "href").and("match", /\/PersonEditor\.php$/);
    });
});

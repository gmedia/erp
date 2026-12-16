export interface Translations {
    common: {
        save: string;
        cancel: string;
        delete: string;
        edit: string;
        add: string;
        create: string;
        update: string;
        submit: string;
        view: string;
        close: string;
        loading: string;
        saving: string;
        deleting: string;
        search: string;
        actions: string;
        export: string;
        reset_filters: string;
        no_results: string;
        confirm: string;
        success: string;
        error: string;
        warning: string;
        fill_details: string;
        view_details: string;
    };
    stockTransfer: {
        qty_received_label: string;
        qty_received_placeholder: string;
    };
    nav: {
        platform: string;
        dashboard: string;
        employees: string;
        positions: string;
        departments: string;
        repository: string;
        documentation: string;
        settings: string;
        logout: string;
        profile: string;
    };
    auth: {
        login: string;
        login_title: string;
        login_description: string;
        email: string;
        password: string;
        remember_me: string;
        forgot_password: string;
        session_check_failed: string;
        retry: string;
    };
    employees: {
        title: string;
        add: string;
        edit: string;
        view: string;
        search_placeholder: string;
        delete_confirm: string;
        columns: {
            name: string;
            email: string;
            department: string;
            position: string;
            hire_date: string;
            created_at: string;
            updated_at: string;
        };
    };
    my_approvals: {
        request_number: string;
        load_failed: string;
        delegated_badge: string;
        delegated_count: string;
        delegated_tooltip: string;
    };
    posted_document: {
        title: string;
        values_locked: string;
    };
    users: {
        title: string;
        description: string;
        add: string;
        edit_user: string;
        dialog_description: string;
        search_placeholder: string;
        loading: string;
        empty_title: string;
        empty_description: string;
        no_employee: string;
        edit_requires_employee: string;
        status_linked: string;
        status_unlinked: string;
        columns: {
            name: string;
            email: string;
            employee: string;
            status: string;
        };
    };
    departments: {
        title: string;
        add: string;
        edit: string;
        view: string;
        search_placeholder: string;
        delete_confirm: string;
        columns: {
            name: string;
            created_at: string;
            updated_at: string;
        };
    };
    positions: {
        title: string;
        add: string;
        edit: string;
        view: string;
        search_placeholder: string;
        delete_confirm: string;
        columns: {
            name: string;
            created_at: string;
            updated_at: string;
        };
    };
    form: {
        name: string;
        name_placeholder: string;
        email: string;
        email_placeholder: string;
        required: string;
    };
    dialog: {
        are_you_sure: string;
        delete_title: string;
    };
    pagination: {
        previous: string;
        next: string;
        page: string;
        of: string;
        rows_per_page: string;
        showing: string;
        to: string;
        entries: string;
    };
    table: {
        no_data: string;
        select_all: string;
        selected: string;
    };
    language: {
        switch: string;
        en: string;
        id: string;
    };
    reports: {
        sections: Record<string, string>;
        selectFilterTitle: string;
        selectFilterBudget: string;
        selectFilterAccount: string;
        selectFilterFiscalYear: string;
        selectFilterCustomer: string;
        selectFilterDefault: string;
        totalRow: string;
        asOfDate: string;
    };
    admin: {
        selectLogo: string;
        noFileSelected: string;
    };
    menu?: Record<string, string>;
}

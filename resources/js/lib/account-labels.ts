type Translate = (key: string) => string;

const translateOrRaw = (t: Translate, key: string, raw: string): string => {
    const translated = t(key);

    return translated === key ? raw : translated;
};

/** Label jenis akun (`asset`, `liability`, ...) sesuai locale aktif. */
export const accountTypeLabel = (t: Translate, type: string): string =>
    translateOrRaw(t, `filter.account_type_${type}`, type);

/** Label saldo normal akun (`debit`/`credit`) sesuai locale aktif. */
export const normalBalanceLabel = (t: Translate, balance: string): string =>
    translateOrRaw(
        t,
        `form_fields.accounts.normal_balance_${balance}`,
        balance,
    );

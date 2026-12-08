import { mobileText } from '../ui/mobileCopy';

const labels = {
    first: 'First',
    previous: 'Previous',
    next: 'Next',
    last: 'Last',
};

export function PaginationButton({ action, disabled, onClick }) {
    return <button className="pagination-button" type="button" disabled={disabled} onClick={onClick}>
        {mobileText(labels[action])}
    </button>;
}

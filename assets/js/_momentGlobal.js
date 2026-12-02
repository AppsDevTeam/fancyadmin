// Must be imported before daterangepicker: its CommonJS branch reads window.moment.
import moment from 'moment';

window.moment = moment;

export default moment;

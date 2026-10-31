/* global wp, ppress_lms_blocks */
(function (wp, config) {
    'use strict';

    if (!wp || !wp.blocks || !config) return;

    var el = wp.element.createElement;
    var __ = wp.i18n.__;
    var InspectorControls = wp.blockEditor.InspectorControls;
    var useBlockProps = wp.blockEditor.useBlockProps;
    var PanelBody = wp.components.PanelBody;
    var SelectControl = wp.components.SelectControl;
    var RangeControl = wp.components.RangeControl;
    var ToggleControl = wp.components.ToggleControl;
    var Disabled = wp.components.Disabled;
    var ServerSideRender = wp.serverSideRender;
    var useSelect = wp.data.useSelect;


    var icons = {
        catalog: 'grid-view',
        myCourses: 'welcome-learn-more',
        enroll: 'cart',
        progress: 'chart-bar',
        outline: 'list-view',
        bundle: 'products'
    };

    function preview(name, attributes) {
        return el(Disabled, null, el(ServerSideRender, {block: name, attributes: attributes}));
    }

    function CourseSelect(props) {
        var courses = useSelect(function (select) {
            return select('core').getEntityRecords('postType', 'ppress_course', {
                per_page: 100,
                status: ['publish', 'draft', 'private'],
                _fields: 'id,title,status'
            });
        }, []);

        var options = [{value: 0, label: __('Current course (in course templates)', 'wp-user-avatar')}];

        (courses || []).forEach(function (course) {
            var title = course.title && course.title.rendered ? course.title.rendered : '#' + course.id;
            var div = document.createElement('div');
            div.innerHTML = title;
            options.push({value: course.id, label: div.textContent + (course.status !== 'publish' ? ' (' + course.status + ')' : '')});
        });

        return el(SelectControl, {
            label: __('Course', 'wp-user-avatar'),
            value: props.value,
            options: options,
            onChange: function (value) {
                props.onChange(parseInt(value, 10) || 0);
            },
            help: courses === null ? __('Loading courses…', 'wp-user-avatar') : ''
        });
    }

    function courseBlock(name, title, description, icon, extraControls) {
        wp.blocks.registerBlockType(name, {
            apiVersion: 2,
            title: title,
            description: description,
            category: config.category,
            icon: icon,
            keywords: [__('course', 'wp-user-avatar'), __('lms', 'wp-user-avatar'), 'profilepress'],
            supports: {html: false, align: ['wide', 'full']},
            edit: function (props) {
                var a = props.attributes;
                var controls = [
                    el(CourseSelect, {
                        key: 'course',
                        value: a.courseId,
                        onChange: function (value) {
                            props.setAttributes({courseId: value});
                        }
                    })
                ];

                if (extraControls) controls = controls.concat(extraControls(props));

                return el('div', useBlockProps(),
                    el(InspectorControls, null, el(PanelBody, {title: __('Settings', 'wp-user-avatar')}, controls)),
                    preview(name, a)
                );
            },
            save: function () {
                return null;
            }
        });
    }

    wp.blocks.registerBlockType('profilepress/course-catalog', {
        apiVersion: 2,
        title: __('Course Catalog', 'wp-user-avatar'),
        description: __('A grid of your courses with prices and progress.', 'wp-user-avatar'),
        category: config.category,
        icon: icons.catalog,
        keywords: [__('courses', 'wp-user-avatar'), __('catalog', 'wp-user-avatar'), 'lms'],
        supports: {html: false, align: ['wide', 'full']},
        edit: function (props) {
            var a = props.attributes;
            var categories = [{value: '', label: __('All categories', 'wp-user-avatar')}].concat(config.categories || []);

            return el('div', useBlockProps(),
                el(InspectorControls, null,
                    el(PanelBody, {title: __('Settings', 'wp-user-avatar')},
                        el(RangeControl, {
                            label: __('Columns', 'wp-user-avatar'), min: 1, max: 4, value: a.columns,
                            onChange: function (v) {
                                props.setAttributes({columns: v});
                            }
                        }),
                        el(RangeControl, {
                            label: __('Courses per page', 'wp-user-avatar'), min: 1, max: 48, value: a.limit,
                            onChange: function (v) {
                                props.setAttributes({limit: v});
                            }
                        }),
                        el(SelectControl, {
                            label: __('Category', 'wp-user-avatar'), value: a.category, options: categories,
                            onChange: function (v) {
                                props.setAttributes({category: v});
                            }
                        }),
                        el(ToggleControl, {
                            label: __('Show search and filters', 'wp-user-avatar'),
                            help: __('Search, category, level and sort controls. Courses are paginated by the number above.', 'wp-user-avatar'),
                            checked: a.showFilters,
                            onChange: function (v) {
                                props.setAttributes({showFilters: v});
                            }
                        }),
                        el(SelectControl, {
                            label: __('Order by', 'wp-user-avatar'), value: a.orderby,
                            options: [
                                {value: 'date', label: __('Newest first', 'wp-user-avatar')},
                                {value: 'title', label: __('Title', 'wp-user-avatar')},
                                {value: 'modified', label: __('Recently updated', 'wp-user-avatar')},
                                {value: 'menu_order', label: __('Custom order', 'wp-user-avatar')}
                            ],
                            onChange: function (v) {
                                props.setAttributes({orderby: v});
                            }
                        })
                    )
                ),
                preview('profilepress/course-catalog', a)
            );
        },
        save: function () {
            return null;
        }
    });

    wp.blocks.registerBlockType('profilepress/my-courses', {
        apiVersion: 2,
        title: __('My Courses', 'wp-user-avatar'),
        description: __('The signed-in student’s courses with progress and a continue button.', 'wp-user-avatar'),
        category: config.category,
        icon: icons.myCourses,
        keywords: [__('courses', 'wp-user-avatar'), __('progress', 'wp-user-avatar'), 'lms'],
        supports: {html: false, align: ['wide', 'full']},
        edit: function (props) {
            var a = props.attributes;
            return el('div', useBlockProps(),
                el(InspectorControls, null,
                    el(PanelBody, {title: __('Settings', 'wp-user-avatar')},
                        el(RangeControl, {
                            label: __('Columns', 'wp-user-avatar'), min: 1, max: 4, value: a.columns,
                            onChange: function (v) {
                                props.setAttributes({columns: v});
                            }
                        })
                    )
                ),
                preview('profilepress/my-courses', a)
            );
        },
        save: function () {
            return null;
        }
    });

    courseBlock(
        'profilepress/course-enroll',
        __('Course Enroll', 'wp-user-avatar'),
        __('Price and enroll button for a course. Shows the student’s progress and a continue button once enrolled.', 'wp-user-avatar'),
        icons.enroll,
        function (props) {
            return [el(ToggleControl, {
                key: 'image',
                label: __('Show course image', 'wp-user-avatar'),
                checked: props.attributes.showImage,
                onChange: function (v) {
                    props.setAttributes({showImage: v});
                }
            })];
        }
    );

    courseBlock(
        'profilepress/course-progress',
        __('Course Progress', 'wp-user-avatar'),
        __('The signed-in student’s progress in a course, with a continue button.', 'wp-user-avatar'),
        icons.progress
    );

    courseBlock(
        'profilepress/course-outline',
        __('Course Outline', 'wp-user-avatar'),
        __('A course’s sections and lessons, with each lesson’s status for the student.', 'wp-user-avatar'),
        icons.outline
    );

    wp.blocks.registerBlockType('profilepress/course-bundle', {
        apiVersion: 2,
        title: __('Course Bundle', 'wp-user-avatar'),
        description: __('Sell several courses together: a membership plan that unlocks two or more courses, with its price, savings and courses.', 'wp-user-avatar'),
        category: config.category,
        icon: icons.bundle,
        keywords: [__('bundle', 'wp-user-avatar'), __('courses', 'wp-user-avatar'), 'lms'],
        supports: {html: false, align: ['wide', 'full']},
        edit: function (props) {
            var a = props.attributes;
            var options = [{value: 0, label: __('Choose a bundle', 'wp-user-avatar')}].concat(config.bundles || []);
            return el('div', useBlockProps(),
                el(InspectorControls, null,
                    el(PanelBody, {title: __('Settings', 'wp-user-avatar')},
                        el(SelectControl, {
                            label: __('Bundle', 'wp-user-avatar'),
                            value: a.planId,
                            options: options,
                            help: (config.bundles || []).length ? '' : __('No bundles yet. Attach one membership plan to two or more courses under Pricing & Access.', 'wp-user-avatar'),
                            onChange: function (v) {
                                props.setAttributes({planId: parseInt(v, 10) || 0});
                            }
                        }),
                        el(RangeControl, {
                            label: __('Columns', 'wp-user-avatar'), min: 1, max: 4, value: a.columns,
                            onChange: function (v) {
                                props.setAttributes({columns: v});
                            }
                        })
                    )
                ),
                preview('profilepress/course-bundle', a)
            );
        },
        save: function () {
            return null;
        }
    });

})(window.wp, window.ppress_lms_blocks);
